<?php

namespace App\Services\Payment;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentProof;
use App\Models\Shop;
use App\Models\ShopSetting;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\File\FileService;
use App\Services\Notification\BusinessNotificationService;
use App\Support\CartMoney;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaymentService
{
    public function __construct(
        private readonly FileService $fileService,
        private readonly BusinessNotificationService $notifications,
        private readonly AuditService $audit,
    ) {}

    /** @param array<string, mixed> $filters */
    public function paginateCustomerPayments(User $user, array $filters): LengthAwarePaginator
    {
        return $this->customerQuery($user, $filters)
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function findCustomerPayment(User $user, int $paymentId): Payment
    {
        return Payment::query()
            ->whereHas('customer', fn (Builder $query) => $query->where('user_id', $user->getKey()))
            ->with(['proofs.file'])
            ->findOrFail($paymentId);
    }

    /** @param array<string, mixed> $filters */
    public function paginateCustomerPaymentsForShop(User $user, Shop $shop, array $filters): LengthAwarePaginator
    {
        return $this->customerQuery($user, $filters)
            ->where('shop_id', $shop->getKey())
            ->when(isset($filters['order_id']), fn (Builder $query) => $query->where('order_id', $filters['order_id']))
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function findCustomerPaymentForShop(User $user, Shop $shop, int $paymentId): Payment
    {
        return Payment::query()
            ->where('shop_id', $shop->getKey())
            ->whereHas('customer', fn (Builder $query) => $query->where('user_id', $user->getKey()))
            ->with(['proofs.file', 'order.shop'])
            ->findOrFail($paymentId);
    }

    /** @return array{label: ?string, requires_proof: bool, instructions: ?string} */
    public function customerPaymentConfiguration(Payment $payment): array
    {
        $setting = ShopSetting::query()
            ->where('shop_id', $payment->shop_id)
            ->where('key', 'checkout.payment_options')
            ->first();
        $options = $setting?->typedValue();
        if (! is_array($options)) {
            return [
                'label' => $payment->method_label,
                'requires_proof' => $payment->requires_proof ?? false,
                'instructions' => $payment->instructions,
            ];
        }

        foreach ($options as $option) {
            if (! is_array($option) || ($option['code'] ?? null) !== $payment->method) {
                continue;
            }

            return [
                'label' => $payment->method_label
                    ?? (is_string($option['label'] ?? null) ? $option['label'] : null),
                'requires_proof' => $payment->requires_proof
                    ?? (($option['requires_proof'] ?? false) === true),
                'instructions' => $payment->instructions
                    ?? (is_string($option['instructions'] ?? null) ? $option['instructions'] : null),
            ];
        }

        return [
            'label' => $payment->method_label,
            'requires_proof' => $payment->requires_proof ?? false,
            'instructions' => $payment->instructions,
        ];
    }

    public function customerCanSubmitProof(Payment $payment): bool
    {
        return $this->customerPaymentConfiguration($payment)['requires_proof']
            && in_array($payment->status, [
                PaymentStatus::Pending,
                PaymentStatus::Submitted,
                PaymentStatus::Rejected,
            ], true);
    }

    public function findShopPayment(Shop $shop, int $paymentId): Payment
    {
        return Payment::query()
            ->forShop((int) $shop->getKey())
            ->with(['order.shop', 'proofs.file'])
            ->findOrFail($paymentId);
    }

    public function paymentForOrder(Order $order): Payment
    {
        return Payment::query()->firstOrCreate(
            ['shop_id' => $order->shop_id, 'order_id' => $order->getKey()],
            [
                'customer_id' => $order->customer_id,
                'method' => $order->payment_method,
                'status' => $this->knownStatus($order->payment_status),
                'currency' => $order->currency,
                'amount' => $order->total,
            ],
        );
    }

    /**
     * @param  array{transaction_reference?: ?string, note?: ?string}  $attributes
     */
    public function submitProof(
        Order $order,
        User $customer,
        UploadedFile $upload,
        array $attributes,
    ): Payment {
        $payment = $this->paymentForOrder($order);
        $this->assertMethodRequiresProof($payment);
        $this->assertProofCanBeSubmitted($payment);
        $file = $this->fileService->store(
            $upload,
            FileCategory::PaymentProof,
            FileVisibility::Private,
            $order->shop,
            $customer,
        );

        try {
            return DB::transaction(function () use ($payment, $file, $customer, $attributes): Payment {
                $lockedPayment = Payment::query()
                    ->where('shop_id', $payment->shop_id)
                    ->lockForUpdate()
                    ->findOrFail($payment->getKey());
                $this->assertProofCanBeSubmitted($lockedPayment);
                $this->assertMethodRequiresProof($lockedPayment);

                PaymentProof::query()->create([
                    'shop_id' => $lockedPayment->shop_id,
                    'payment_id' => $lockedPayment->getKey(),
                    'file_id' => $file->getKey(),
                    'uploaded_by' => $customer->getKey(),
                    'transaction_reference' => $attributes['transaction_reference'] ?? null,
                    'note' => $attributes['note'] ?? null,
                ]);
                $lockedPayment->status = PaymentStatus::Submitted;
                $lockedPayment->transaction_reference = $attributes['transaction_reference']
                    ?? $lockedPayment->transaction_reference;
                $lockedPayment->customer_note = $attributes['note'] ?? $lockedPayment->customer_note;
                $lockedPayment->save();
                $lockedPayment->order()->update(['payment_status' => PaymentStatus::Submitted->value]);
                $this->notifications->notifyShopTeam(
                    $lockedPayment->order->shop,
                    'payment_submitted',
                    'Payment proof submitted',
                    "Payment proof was submitted for order {$lockedPayment->order->order_number}.",
                    context: [
                        'payment_id' => $lockedPayment->getKey(),
                        'order_id' => $lockedPayment->order_id,
                    ],
                );

                return $lockedPayment->refresh()->load(['proofs.file', 'order']);
            }, 3);
        } catch (Throwable $exception) {
            $this->fileService->delete($file);

            throw $exception;
        }
    }

    public function verify(Payment $payment, User $actor, ?string $note = null): Payment
    {
        return $this->transition($payment, $actor, PaymentStatus::Verified, $note);
    }

    public function reject(Payment $payment, User $actor, string $reason): Payment
    {
        return $this->transition($payment, $actor, PaymentStatus::Rejected, $reason);
    }

    public function markPaid(Payment $payment, User $actor, string $source): Payment
    {
        if (! in_array($source, ['verified_payment', 'cod_collection', 'gateway_confirmation'], true)) {
            throw ValidationException::withMessages([
                'source' => ['The payment source is not an accepted backend confirmation workflow.'],
            ]);
        }

        abort_unless($actor->hasPermission('payments.verify', $payment->order->shop), 403);

        if ($source === 'cod_collection') {
            return $this->collectCashOnDelivery($payment, $actor);
        }

        return DB::transaction(function () use ($payment, $actor, $source): Payment {
            $lockedPayment = $this->lockPayment($payment);
            if ($lockedPayment->status !== PaymentStatus::Verified) {
                throw ValidationException::withMessages([
                    'status' => ['This payment cannot be marked paid from its current status.'],
                ]);
            }

            $this->setStatus($lockedPayment, $actor, PaymentStatus::Paid, null, $source);

            return $lockedPayment->refresh()->load(['proofs.file', 'order']);
        }, 3);
    }

    public function collectCashOnDelivery(Payment $payment, User $actor): Payment
    {
        abort_unless($actor->hasPermission('payments.verify', $payment->order->shop), 403);

        return DB::transaction(function () use ($payment, $actor): Payment {
            $lockedPayment = $this->lockPayment($payment);
            $order = Order::query()
                ->where('shop_id', $lockedPayment->shop_id)
                ->lockForUpdate()
                ->findOrFail($lockedPayment->order_id);

            if ($order->status !== OrderStatus::Delivered) {
                throw ValidationException::withMessages([
                    'order' => ['Cash on delivery can only be collected after the order is delivered.'],
                ]);
            }

            if (! in_array($lockedPayment->method, ['cash_on_delivery', 'deposit_cod'], true)) {
                throw ValidationException::withMessages([
                    'payment' => ['This order does not have a cash-on-delivery balance.'],
                ]);
            }

            $allowedStatuses = $lockedPayment->method === 'deposit_cod'
                ? [PaymentStatus::Verified]
                : [PaymentStatus::Pending, PaymentStatus::Verified];
            if (! in_array($lockedPayment->status, $allowedStatuses, true)) {
                throw ValidationException::withMessages([
                    'status' => ['The cash-on-delivery amount cannot be collected in this payment state.'],
                ]);
            }

            $totalCents = CartMoney::toCents((string) $order->total);
            $advanceCents = $lockedPayment->method === 'cash_on_delivery'
                ? 0
                : CartMoney::toCents((string) $lockedPayment->amount);
            $collectedCents = CartMoney::toCents((string) $lockedPayment->cod_collected_amount);
            $codAmountCents = max(0, $totalCents - $advanceCents - $collectedCents);
            if ($codAmountCents < 1) {
                throw ValidationException::withMessages([
                    'payment' => ['There is no remaining cash-on-delivery amount to collect.'],
                ]);
            }

            $lockedPayment->cod_collected_amount = CartMoney::fromCents($collectedCents + $codAmountCents);
            $lockedPayment->cod_collected_at = now();
            $lockedPayment->cod_collected_by = $actor->getKey();
            $lockedPayment->save();
            $lockedPayment->setRelation('order', $order);
            $this->setStatus($lockedPayment, $actor, PaymentStatus::Paid, null, 'cod_collection');

            return $lockedPayment->refresh()->load(['proofs.file', 'order']);
        }, 3);
    }

    /** @param array<string, mixed> $filters */
    private function customerQuery(User $user, array $filters): Builder
    {
        $query = Payment::query()
            ->whereHas('customer', fn (Builder $customer) => $customer->where('user_id', $user->getKey()))
            ->with(['proofs.file', 'order.shop']);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    private function assertProofCanBeSubmitted(Payment $payment): void
    {
        if (! in_array($payment->status, [
            PaymentStatus::Pending,
            PaymentStatus::Submitted,
            PaymentStatus::Rejected,
        ], true)) {
            throw ValidationException::withMessages([
                'payment' => ['A proof cannot be submitted for a payment in its current status.'],
            ]);
        }
    }

    private function assertMethodRequiresProof(Payment $payment): void
    {
        if (! $this->customerCanSubmitProof($payment)) {
            throw ValidationException::withMessages([
                'payment' => ['A proof cannot be submitted for this payment in its current state.'],
            ]);
        }
    }

    private function transition(
        Payment $payment,
        User $actor,
        PaymentStatus $to,
        ?string $note,
    ): Payment {
        return DB::transaction(function () use ($payment, $actor, $to, $note): Payment {
            $lockedPayment = $this->lockPayment($payment);
            if ($lockedPayment->status !== PaymentStatus::Submitted) {
                throw ValidationException::withMessages([
                    'status' => ['Only submitted payments can be verified or rejected.'],
                ]);
            }

            $this->setStatus($lockedPayment, $actor, $to, $note, 'shop_review');

            return $lockedPayment->refresh()->load(['proofs.file', 'order']);
        }, 3);
    }

    private function setStatus(
        Payment $payment,
        User $actor,
        PaymentStatus $to,
        ?string $note,
        string $source,
    ): void {
        $from = $payment->status;
        $payment->status = $to;
        if ($to === PaymentStatus::Verified) {
            $payment->verified_by = $actor->getKey();
            $payment->verified_at = now();
        }
        if ($to === PaymentStatus::Paid) {
            $payment->paid_at = now();
        }
        if (in_array($to, [PaymentStatus::Verified, PaymentStatus::Rejected], true)) {
            $payment->shop_note = $note;
        } elseif ($note !== null) {
            $payment->shop_note = $note;
        }
        $payment->save();
        $payment->order()->update(['payment_status' => $to->value]);

        $this->audit->record(
            match ($to) {
                PaymentStatus::Verified => 'payment.verified',
                PaymentStatus::Rejected => 'payment.rejected',
                PaymentStatus::Paid => 'payment.paid',
                default => 'payment.status_changed',
            },
            'payments',
            $payment,
            $actor,
            oldValues: ['status' => $from->value],
            newValues: [
                'status' => $to->value,
                'source' => $source,
                'note' => $note,
            ],
        );
        if (in_array($to, [PaymentStatus::Verified, PaymentStatus::Rejected], true)) {
            $customerUser = $payment->customer?->user;
            if ($customerUser) {
                $event = $to === PaymentStatus::Verified ? 'payment_verified' : 'payment_rejected';
                $this->notifications->notifyUser(
                    $customerUser,
                    $event,
                    $to === PaymentStatus::Verified ? 'Payment verified' : 'Payment rejected',
                    $to === PaymentStatus::Verified
                        ? "Payment for order {$payment->order->order_number} has been verified."
                        : "Payment for order {$payment->order->order_number} was rejected.",
                    (int) $payment->shop_id,
                    '/api/v1/payments/'.$payment->getKey(),
                    ['payment_id' => $payment->getKey(), 'order_id' => $payment->order_id],
                );
            }
        }
    }

    private function lockPayment(Payment $payment): Payment
    {
        return Payment::query()
            ->where('shop_id', $payment->shop_id)
            ->lockForUpdate()
            ->findOrFail($payment->getKey());
    }

    private function knownStatus(string $status): PaymentStatus
    {
        return PaymentStatus::tryFrom($status) ?? PaymentStatus::Pending;
    }
}
