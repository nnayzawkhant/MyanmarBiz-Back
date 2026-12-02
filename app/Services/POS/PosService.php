<?php

namespace App\Services\POS;

use App\Enums\InventoryTransactionType;
use App\Models\Inventory;
use App\Models\PosCashMovement;
use App\Models\PosPayment;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\Discount\DiscountCalculationService;
use App\Services\Inventory\InventoryService;
use App\Services\Notification\BusinessNotificationService;
use App\Support\CartMoney;
use App\Support\InventoryQuantity;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PosService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly DiscountCalculationService $discountCalculator,
        private readonly BusinessNotificationService $notifications,
        private readonly AuditService $auditService,
    ) {}

    public function openSession(Shop $shop, User $cashier, string $openingCash): PosSession
    {
        return DB::transaction(function () use ($shop, $cashier, $openingCash): PosSession {
            User::query()->lockForUpdate()->findOrFail($cashier->getKey());
            $existing = PosSession::query()
                ->forShop((int) $shop->getKey())
                ->where('user_id', $cashier->getKey())
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'session' => ['You already have an open POS session for this shop.'],
                ]);
            }

            $session = PosSession::query()->create([
                'shop_id' => $shop->getKey(),
                'user_id' => $cashier->getKey(),
                'status' => 'open',
                'opening_cash' => $openingCash,
                'opened_at' => now(),
            ]);
            $this->audit($cashier, $shop, 'pos.session_opened', $session, null, [
                'opening_cash' => $openingCash,
            ]);

            return $session;
        }, 3);
    }

    public function currentSession(Shop $shop, User $cashier): ?PosSession
    {
        return PosSession::query()
            ->forShop((int) $shop->getKey())
            ->where('user_id', $cashier->getKey())
            ->where('status', 'open')
            ->with('cashier')
            ->latest('opened_at')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<PosSession>
     */
    public function paginateSessions(Shop $shop, array $filters): LengthAwarePaginator
    {
        $query = PosSession::query()
            ->forShop((int) $shop->getKey())
            ->with('cashier');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function closeSession(Shop $shop, int $sessionId, User $actor, string $actualCash): PosSession
    {
        return DB::transaction(function () use ($shop, $sessionId, $actor, $actualCash): PosSession {
            $session = PosSession::query()
                ->forShop((int) $shop->getKey())
                ->lockForUpdate()
                ->findOrFail($sessionId);
            if ($session->status !== 'open') {
                throw ValidationException::withMessages([
                    'session' => ['This POS session is already closed.'],
                ]);
            }

            $cashSalesCents = $this->paymentCents($session, 'payment', 'cash');
            $otherPaymentsCents = $this->paymentCents($session, 'payment', null, exceptMethod: 'cash');
            $cashInCents = $this->cashMovementCents($session, 'cash_in');
            $cashOutCents = $this->cashMovementCents($session, 'cash_out');
            $refundCents = $this->paymentCents($session, 'refund');
            $cashRefundCents = $this->paymentCents($session, 'refund', 'cash');
            $openingCents = CartMoney::toCents((string) $session->opening_cash);
            $actualCents = CartMoney::toCents($actualCash);
            $expectedCents = $openingCents + $cashSalesCents + $cashInCents - $cashOutCents - $cashRefundCents;
            $session->status = 'closed';
            $session->cash_sales = CartMoney::fromCents($cashSalesCents);
            $session->other_payments = CartMoney::fromCents($otherPaymentsCents);
            $session->cash_in = CartMoney::fromCents($cashInCents);
            $session->cash_out = CartMoney::fromCents($cashOutCents);
            $session->refunds = CartMoney::fromCents($refundCents);
            $session->expected_cash = CartMoney::fromCents($expectedCents);
            $session->actual_cash = CartMoney::fromCents($actualCents);
            $session->difference = CartMoney::fromCents($actualCents - $expectedCents);
            $session->closed_at = now();
            $session->save();
            $this->audit($actor, $shop, 'pos.session_closed', $session, ['status' => 'open'], [
                'status' => 'closed',
                'opening_cash' => $session->opening_cash,
                'cash_sales' => $session->cash_sales,
                'other_payments' => $session->other_payments,
                'cash_in' => $session->cash_in,
                'cash_out' => $session->cash_out,
                'refunds' => $session->refunds,
                'expected_cash' => $session->expected_cash,
                'actual_cash' => $session->actual_cash,
                'difference' => $session->difference,
            ]);
            $this->notifications->notifyShopTeam(
                $shop,
                'pos_session_closed',
                'POS session closed',
                "The POS session for {$session->cashier?->name} has been closed.",
                roles: ['shop-owner', 'shop-manager', 'cashier'],
                url: '/api/v1/shop/pos/sessions/current',
                context: [
                    'session_id' => $session->getKey(),
                    'cashier_id' => $session->user_id,
                    'expected_cash' => $session->expected_cash,
                    'actual_cash' => $session->actual_cash,
                    'cash_in' => $session->cash_in,
                    'cash_out' => $session->cash_out,
                    'difference' => $session->difference,
                ],
            );

            return $session->refresh()->load('cashier');
        }, 3);
    }

    /**
     * @param  array{direction: string, amount: string, reason: string}  $attributes
     */
    public function recordCashMovement(
        Shop $shop,
        int $sessionId,
        User $actor,
        array $attributes,
        string $idempotencyKey,
    ): PosCashMovement {
        $keyHash = hash('sha256', $idempotencyKey);
        $requestHash = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($shop, $sessionId, $actor, $attributes, $keyHash, $requestHash): PosCashMovement {
                $existing = PosCashMovement::query()
                    ->forShop((int) $shop->getKey())
                    ->where('pos_session_id', $sessionId)
                    ->where('recorded_by', $actor->getKey())
                    ->where('idempotency_hash', $keyHash)
                    ->first();
                if ($existing) {
                    if (! hash_equals($existing->request_hash, $requestHash)) {
                        throw new ConflictHttpException('This idempotency key was already used with different cash movement details.');
                    }

                    return $existing->load('recorder');
                }

                $session = PosSession::query()
                    ->forShop((int) $shop->getKey())
                    ->lockForUpdate()
                    ->findOrFail($sessionId);
                if ($session->status !== 'open') {
                    throw ValidationException::withMessages([
                        'session' => ['Cash movements can only be recorded for an open POS session.'],
                    ]);
                }

                $movement = PosCashMovement::query()->create([
                    'shop_id' => $shop->getKey(),
                    'pos_session_id' => $session->getKey(),
                    'recorded_by' => $actor->getKey(),
                    ...$attributes,
                    'idempotency_hash' => $keyHash,
                    'request_hash' => $requestHash,
                    'recorded_at' => now(),
                ]);
                $this->audit($actor, $shop, 'pos.cash_movement_recorded', $movement, null, [
                    'direction' => $movement->direction,
                    'amount' => $movement->amount,
                    'reason' => $movement->reason,
                ]);

                return $movement->load('recorder');
            }, 3);
        } catch (QueryException $exception) {
            $existing = PosCashMovement::query()
                ->forShop((int) $shop->getKey())
                ->where('pos_session_id', $sessionId)
                ->where('recorded_by', $actor->getKey())
                ->where('idempotency_hash', $keyHash)
                ->first();
            if (! $existing) {
                throw $exception;
            }

            if (! hash_equals($existing->request_hash, $requestHash)) {
                throw new ConflictHttpException('This idempotency key was already used with different cash movement details.');
            }

            return $existing->load('recorder');
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<PosCashMovement>
     */
    public function paginateCashMovements(Shop $shop, int $sessionId, array $filters): LengthAwarePaginator
    {
        $session = PosSession::query()
            ->forShop((int) $shop->getKey())
            ->findOrFail($sessionId);

        return $session->cashMovements()
            ->with('recorder')
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @param  array{items: list<array{product_id: int, variant_id?: int|null, quantity: string}>, payment_method: string, amount_received?: ?string, discount_code?: ?string, customer_id?: ?int, customer_name?: ?string, customer_phone?: ?string, payment_reference?: ?string}  $attributes
     */
    public function createSale(
        Shop $shop,
        User $cashier,
        array $attributes,
        string $idempotencyKey,
    ): PosSale {
        $keyHash = hash('sha256', $idempotencyKey);
        $requestHash = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($shop, $cashier, $attributes, $keyHash, $requestHash): PosSale {
                $existing = PosSale::query()
                    ->forShop((int) $shop->getKey())
                    ->where('cashier_id', $cashier->getKey())
                    ->where('idempotency_hash', $keyHash)
                    ->first();
                if ($existing) {
                    if (! hash_equals($existing->request_hash, $requestHash)) {
                        throw new ConflictHttpException('This idempotency key was already used with different sale details.');
                    }

                    return $existing->load(['items', 'payments', 'cashier', 'shopCustomer']);
                }

                $session = PosSession::query()
                    ->forShop((int) $shop->getKey())
                    ->where('user_id', $cashier->getKey())
                    ->where('status', 'open')
                    ->lockForUpdate()
                    ->first();
                if (! $session) {
                    throw ValidationException::withMessages([
                        'session' => ['Open a POS session before recording a sale.'],
                    ]);
                }

                $shopCustomer = $this->resolveCustomer($shop, $attributes['customer_id'] ?? null);
                $lines = $this->priceLines($shop, $attributes['items']);
                $this->validateStock($lines, $shop);
                $subtotalCents = array_sum(array_column($lines, 'subtotal_cents'));
                $discount = $this->discountCalculator->calculate(
                    $shop,
                    $shopCustomer,
                    $attributes['discount_code'] ?? null,
                    $subtotalCents,
                    $lines,
                );
                $discountCents = $discount['amount_cents'];
                $lineDiscounts = $discount['line_discount_cents'];
                $totalCents = $subtotalCents - $discountCents;
                if ($totalCents <= 0) {
                    throw ValidationException::withMessages([
                        'discount_code' => ['The discount must leave a positive amount due.'],
                    ]);
                }
                $amountReceivedCents = CartMoney::toCents((string) ($attributes['amount_received'] ?? CartMoney::fromCents($totalCents)));
                if ($attributes['payment_method'] === 'cash' && $amountReceivedCents < $totalCents) {
                    throw ValidationException::withMessages([
                        'amount_received' => ['The amount received must cover the amount due.'],
                    ]);
                }
                if ($attributes['payment_method'] !== 'cash' && $amountReceivedCents !== $totalCents) {
                    throw ValidationException::withMessages([
                        'amount_received' => ['Non-cash payments must match the amount due exactly.'],
                    ]);
                }
                $changeCents = $attributes['payment_method'] === 'cash'
                    ? $amountReceivedCents - $totalCents
                    : 0;

                $session->receipt_sequence++;
                $session->save();
                $sale = PosSale::query()->create([
                    'shop_id' => $shop->getKey(),
                    'pos_session_id' => $session->getKey(),
                    'cashier_id' => $cashier->getKey(),
                    'customer_id' => $shopCustomer?->customer_id,
                    'shop_customer_id' => $shopCustomer?->getKey(),
                    'receipt_number' => sprintf('POS-%d-%06d', $session->getKey(), $session->receipt_sequence),
                    'status' => 'completed',
                    'idempotency_hash' => $keyHash,
                    'request_hash' => $requestHash,
                    'discount_code' => $discount['model']?->code,
                    'subtotal' => CartMoney::fromCents($subtotalCents),
                    'discount_total' => CartMoney::fromCents($discountCents),
                    'total' => CartMoney::fromCents($totalCents),
                    'currency' => $shop->currency,
                    'customer_name' => $shopCustomer?->name ?? $attributes['customer_name'] ?? null,
                    'customer_phone' => $shopCustomer?->phone ?? $attributes['customer_phone'] ?? null,
                    'sold_at' => now(),
                ]);

                foreach ($lines as $index => $line) {
                    /** @var Product $product */
                    $product = $line['product'];
                    /** @var ProductVariant|null $variant */
                    $variant = $line['variant'];
                    $sale->items()->create([
                        'shop_id' => $shop->getKey(),
                        'product_id' => $product->getKey(),
                        'product_variant_id' => $variant?->getKey(),
                        'product_name' => $product->name,
                        'sku' => $variant?->sku ?? $product->sku,
                        'barcode' => $variant?->barcode ?? $product->barcode,
                        'variant_snapshot' => $variant?->attributes,
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['unit_price'],
                        'cost_price' => $variant?->cost_price ?? $product->cost_price,
                        'discount' => CartMoney::fromCents($lineDiscounts[$index]),
                        'subtotal' => CartMoney::fromCents($line['subtotal_cents']),
                    ]);

                    if ($variant?->track_inventory ?? $product->track_inventory) {
                        $this->inventoryService->recordChange(
                            $product,
                            $variant,
                            InventoryTransactionType::Sale,
                            '-'.$line['quantity'],
                            'POS sale '.$sale->receipt_number,
                            $cashier,
                            'pos_sale',
                            (int) $sale->getKey(),
                        );
                    }
                }

                $sale->payments()->create([
                    'shop_id' => $shop->getKey(),
                    'kind' => 'payment',
                    'method' => $attributes['payment_method'],
                    'amount' => CartMoney::fromCents($totalCents),
                    'amount_received' => CartMoney::fromCents($amountReceivedCents),
                    'change_amount' => CartMoney::fromCents($changeCents),
                    'reference' => $attributes['payment_reference'] ?? null,
                    'recorded_by' => $cashier->getKey(),
                    'recorded_at' => now(),
                ]);
                if ($discount['model']) {
                    $discount['model']->increment('usage_count');
                }

                $this->audit($cashier, $shop, 'pos.sale_created', $sale, null, [
                    'receipt_number' => $sale->receipt_number,
                    'total' => $sale->total,
                    'payment_method' => $attributes['payment_method'],
                ]);

                return $sale->load(['items', 'payments', 'cashier', 'shopCustomer']);
            }, 3);
        } catch (QueryException $exception) {
            $existing = PosSale::query()
                ->forShop((int) $shop->getKey())
                ->where('cashier_id', $cashier->getKey())
                ->where('idempotency_hash', $keyHash)
                ->first();
            if (! $existing) {
                throw $exception;
            }

            if (! hash_equals($existing->request_hash, $requestHash)) {
                throw new ConflictHttpException('This idempotency key was already used with different sale details.');
            }

            return $existing->load(['items', 'payments', 'cashier', 'shopCustomer']);
        }
    }

    public function findSale(Shop $shop, int $saleId): PosSale
    {
        return PosSale::query()
            ->forShop((int) $shop->getKey())
            ->with(['items', 'payments', 'cashier', 'shopCustomer', 'session'])
            ->findOrFail($saleId);
    }

    /** @param array<string, mixed> $filters
     * @return LengthAwarePaginator<PosSale>
     */
    public function paginateSales(Shop $shop, array $filters): LengthAwarePaginator
    {
        $query = PosSale::query()
            ->forShop((int) $shop->getKey())
            ->with(['items', 'payments', 'cashier', 'shopCustomer']);
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('receipt_number', 'like', $search)
                    ->orWhere('customer_name', 'like', $search);
            });
        }

        $sort = $filters['sort'] ?? '-sold_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');
        $column = in_array($column, ['sold_at', 'total', 'receipt_number'], true) ? $column : 'sold_at';

        return $query->orderBy($column, $direction)->orderBy('id', $direction)
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function refund(Shop $shop, PosSale $sale, User $actor, ?string $reason): PosSale
    {
        return DB::transaction(function () use ($shop, $sale, $actor, $reason): PosSale {
            $lockedSale = PosSale::query()
                ->forShop((int) $shop->getKey())
                ->lockForUpdate()
                ->findOrFail($sale->getKey());
            if ($lockedSale->status !== 'completed') {
                throw ValidationException::withMessages([
                    'sale' => ['Only completed sales can be refunded, and each sale can be refunded once.'],
                ]);
            }

            $lockedSale->load(['items.product' => fn ($query) => $query->withTrashed(), 'items.variant' => fn ($query) => $query->withTrashed(), 'payments']);
            foreach ($lockedSale->items as $item) {
                $product = $item->product;
                if (! $product) {
                    throw ValidationException::withMessages([
                        'sale' => ['A sale product is no longer available for inventory return.'],
                    ]);
                }
                $this->inventoryService->recordChange(
                    $product,
                    $item->variant,
                    InventoryTransactionType::Return,
                    (string) $item->quantity,
                    'POS refund '.$lockedSale->receipt_number.($reason ? ': '.$reason : ''),
                    $actor,
                    'pos_sale',
                    (int) $lockedSale->getKey(),
                );
            }

            foreach ($lockedSale->payments->where('kind', 'payment') as $payment) {
                $lockedSale->payments()->create([
                    'shop_id' => $shop->getKey(),
                    'kind' => 'refund',
                    'method' => $payment->method,
                    'amount' => $payment->amount,
                    'reference' => $payment->reference,
                    'recorded_by' => $actor->getKey(),
                    'recorded_at' => now(),
                ]);
            }

            $lockedSale->status = 'refunded';
            $lockedSale->refunded_at = now();
            $lockedSale->save();
            $this->audit($actor, $shop, 'pos.sale_refunded', $lockedSale, ['status' => 'completed'], [
                'status' => 'refunded',
                'amount' => $lockedSale->total,
                'reason' => $reason,
            ]);

            return $lockedSale->refresh()->load(['items', 'payments', 'cashier', 'shopCustomer', 'session']);
        }, 3);
    }

    /** @return array<string, string> */
    public function closingSummary(PosSession $session): array
    {
        return [
            'opening_cash' => $session->opening_cash,
            'cash_sales' => $session->cash_sales,
            'other_payments' => $session->other_payments,
            'refunds' => $session->refunds,
            'expected_cash' => $session->expected_cash,
            'actual_cash' => $session->actual_cash,
            'difference' => $session->difference,
        ];
    }

    /**
     * @param  list<array{product_id: int, variant_id?: int|null, quantity: string}>  $items
     * @return list<array{product: Product, variant: ProductVariant|null, quantity: string, unit_price: string, subtotal_cents: int}>
     */
    private function priceLines(Shop $shop, array $items): array
    {
        $lines = [];
        foreach ($items as $index => $item) {
            $product = Product::query()
                ->forShop((int) $shop->getKey())
                ->where('status', 'active')
                ->lockForUpdate()
                ->find($item['product_id']);
            if (! $product) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => ['The product is not active in this shop.'],
                ]);
            }
            $variant = null;
            if (isset($item['variant_id'])) {
                $variant = ProductVariant::query()
                    ->forShop((int) $shop->getKey())
                    ->where('product_id', $product->getKey())
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->find($item['variant_id']);
                if (! $variant) {
                    throw ValidationException::withMessages([
                        "items.{$index}.variant_id" => ['The variant does not belong to this active product.'],
                    ]);
                }
            } elseif ($product->variantsIncludingDeleted()->exists()) {
                throw ValidationException::withMessages([
                    "items.{$index}.variant_id" => ['Select a variant for this product.'],
                ]);
            }

            $unitPrice = $variant?->price ?? $product->selling_price;
            $quantity = (string) $item['quantity'];
            $subtotal = CartMoney::lineTotal((string) $unitPrice, $quantity);
            $lines[] = [
                'product' => $product,
                'variant' => $variant,
                'quantity' => $quantity,
                'unit_price' => (string) $unitPrice,
                'subtotal_cents' => CartMoney::toCents($subtotal),
            ];
        }

        return $lines;
    }

    private function resolveCustomer(Shop $shop, ?int $customerId): ?ShopCustomer
    {
        if ($customerId === null) {
            return null;
        }

        $shopCustomer = ShopCustomer::query()
            ->where('shop_id', $shop->getKey())
            ->where('customer_id', $customerId)
            ->where('status', 'active')
            ->first();
        if (! $shopCustomer) {
            throw ValidationException::withMessages([
                'customer_id' => ['The selected customer is not active in this shop.'],
            ]);
        }

        return $shopCustomer;
    }

    /**
     * @param  list<array{product: Product, variant: ProductVariant|null, quantity: string, unit_price: string, subtotal_cents: int}>  $lines
     */
    private function validateStock(array $lines, Shop $shop): void
    {
        foreach ($lines as $index => $line) {
            $product = $line['product'];
            $variant = $line['variant'];
            if (! ($variant?->track_inventory ?? $product->track_inventory)
                || ($variant?->allow_backorder ?? $product->allow_backorder)) {
                continue;
            }

            $inventoryQuery = Inventory::query()
                ->where('shop_id', $shop->getKey())
                ->where('product_id', $product->getKey());
            $variant
                ? $inventoryQuery->where('product_variant_id', $variant->getKey())
                : $inventoryQuery->whereNull('product_variant_id');
            $inventory = $inventoryQuery->lockForUpdate()->first();
            $available = $inventory
                ? InventoryQuantity::toUnits($inventory->quantity) - InventoryQuantity::toUnits($inventory->reserved_quantity)
                : 0;
            if ($available < InventoryQuantity::toUnits($line['quantity'])) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => ['There is not enough available stock for this sale.'],
                ]);
            }
        }
    }

    private function paymentCents(
        PosSession $session,
        string $kind,
        ?string $method = null,
        ?string $exceptMethod = null,
    ): int {
        $query = PosPayment::query()
            ->where('shop_id', $session->shop_id)
            ->where('kind', $kind)
            ->whereHas('sale', fn (Builder $sale) => $sale->where('pos_session_id', $session->getKey()));
        if ($method !== null) {
            $query->where('method', $method);
        }
        if ($exceptMethod !== null) {
            $query->where('method', '!=', $exceptMethod);
        }

        $sum = $query->sum('amount');

        return $sum === null || (string) $sum === '' ? 0 : CartMoney::toCents((string) $sum);
    }

    private function cashMovementCents(PosSession $session, string $direction): int
    {
        $sum = PosCashMovement::query()
            ->forShop((int) $session->shop_id)
            ->where('pos_session_id', $session->getKey())
            ->where('direction', $direction)
            ->sum('amount');

        return $sum === null || (string) $sum === '' ? 0 : CartMoney::toCents((string) $sum);
    }

    private function audit(
        User $actor,
        Shop $shop,
        string $action,
        PosSession|PosSale|PosCashMovement $entity,
        ?array $old,
        ?array $new,
    ): void {
        $this->auditService->record($action, 'pos', $entity, $actor, $shop, $old, $new);
    }
}
