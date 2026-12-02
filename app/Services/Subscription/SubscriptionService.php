<?php

namespace App\Services\Subscription;

use App\Exceptions\SubscriptionFeatureUnavailableException;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Services\Audit\AuditService;
use App\Support\CartMoney;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SubscriptionService
{
    public function __construct(private readonly AuditService $audit) {}

    public function plans(bool $activeOnly = true): Collection
    {
        $query = SubscriptionPlan::query()->with('features')->orderBy('sort_order')->orderBy('id');
        if ($activeOnly) {
            $query->available();
        }

        return $query->get();
    }

    /** @param array<string, mixed> $attributes */
    public function createPlan(array $attributes): SubscriptionPlan
    {
        return DB::transaction(function () use ($attributes): SubscriptionPlan {
            $features = $attributes['features'];
            unset($attributes['features']);
            if (isset($attributes['currency'])) {
                $attributes['currency'] = strtoupper($attributes['currency']);
            }
            $plan = SubscriptionPlan::query()->create($attributes);
            $this->syncFeatures($plan, $features);

            return $plan->load('features');
        });
    }

    /** @param array<string, mixed> $attributes */
    public function updatePlan(SubscriptionPlan $plan, array $attributes): SubscriptionPlan
    {
        return DB::transaction(function () use ($plan, $attributes): SubscriptionPlan {
            if (
                $plan->slug === 'free'
                && (($attributes['slug'] ?? 'free') !== 'free'
                    || (array_key_exists('is_active', $attributes) && ! (bool) $attributes['is_active']))
            ) {
                throw ValidationException::withMessages([
                    'plan' => ['The default Free plan must remain active and keep its reserved slug.'],
                ]);
            }
            $features = $attributes['features'];
            unset($attributes['features']);
            if (isset($attributes['currency'])) {
                $attributes['currency'] = strtoupper($attributes['currency']);
            }
            $plan->fill($attributes)->save();
            $this->syncFeatures($plan, $features);

            return $plan->refresh()->load('features');
        });
    }

    public function deletePlan(SubscriptionPlan $plan): void
    {
        if ($plan->subscriptions()->whereIn('status', ['trial', 'active', 'past_due', 'suspended'])->exists()) {
            throw ValidationException::withMessages([
                'plan' => ['A plan with current subscriptions cannot be deleted.'],
            ]);
        }

        if ($plan->slug === 'free') {
            throw ValidationException::withMessages([
                'plan' => ['The default Free plan cannot be deleted.'],
            ]);
        }

        $plan->delete();
    }

    public function current(Shop $shop): Subscription
    {
        $current = $shop->subscriptions()
            ->whereIn('status', ['trial', 'active', 'past_due', 'suspended'])
            ->latest('id')
            ->first();

        if ($current) {
            if ($current->status === 'suspended') {
                return $current->load(['plan.features', 'payments' => fn ($query) => $query->latest()->limit(5)]);
            }
            if ($current->status === 'trial' && $current->trial_ends_at?->isPast()) {
                $current->forceFill([
                    'status' => $current->payments()->whereIn('status', ['pending', 'failed'])->exists()
                        ? 'past_due'
                        : 'expired',
                ])->save();
                if ($current->status === 'expired') {
                    return $this->freeSubscription($shop);
                }
            }

            if ($current->ends_at?->isPast()) {
                $current->forceFill(['status' => 'expired'])->save();

                return $this->freeSubscription($shop);
            }

            return $current->load(['plan.features', 'payments' => fn ($query) => $query->latest()->limit(5)]);
        }

        return $this->freeSubscription($shop);
    }

    /** @param array<string, mixed> $attributes */
    public function subscribe(Shop $shop, array $attributes): Subscription
    {
        return DB::transaction(function () use ($shop, $attributes): Subscription {
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($shop->getKey());
            if ($lockedShop->subscription_cancellation_reason !== null) {
                $lockedShop->forceFill(['subscription_cancellation_reason' => null])->save();
            }
            $plan = SubscriptionPlan::query()->available()->with('features')->findOrFail($attributes['plan_id']);
            $existing = $lockedShop->subscriptions()
                ->whereIn('status', ['trial', 'active', 'past_due', 'suspended'])
                ->lockForUpdate()
                ->with('plan')
                ->first();
            if ($existing) {
                if ($existing->plan->slug !== 'free' || $plan->slug === 'free') {
                    throw ValidationException::withMessages([
                        'subscription' => ['Cancel or resolve the current subscription before selecting another plan.'],
                    ]);
                }

                $previousStatus = $existing->status;
                $existing->forceFill([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                    'ends_at' => now(),
                ])->save();
                $this->audit->record('subscription.changed', 'subscriptions', $existing, shop: $lockedShop, oldValues: [
                    'status' => $previousStatus,
                ], newValues: [
                    'status' => $existing->status,
                    'upgraded_to_plan_id' => $plan->getKey(),
                ]);
            }

            $now = now();
            $isFree = CartMoney::toCents($plan->price) === 0;
            $hasTrial = $plan->trial_days > 0;
            $status = $hasTrial ? 'trial' : ($isFree ? 'active' : 'past_due');
            $subscription = $lockedShop->subscriptions()->create([
                'subscription_plan_id' => $plan->getKey(),
                'status' => $status,
                'trial_ends_at' => $hasTrial ? $now->copy()->addDays($plan->trial_days) : null,
                'starts_at' => $status === 'active' ? $now : null,
                'next_billing_at' => $hasTrial
                    ? $now->copy()->addDays($plan->trial_days)
                    : ($status === 'active' ? $this->nextBillingDate($plan, $now) : null),
            ]);

            if (! $isFree) {
                $subscription->payments()->create([
                    'shop_id' => $lockedShop->getKey(),
                    'amount' => $plan->price,
                    'currency' => $plan->currency,
                    'status' => 'pending',
                    'method' => $attributes['payment_method'] ?? null,
                    'reference' => $attributes['payment_reference'] ?? null,
                    'metadata' => ['billing_interval' => $plan->billing_interval],
                ]);
            }
            $this->audit->record('subscription.changed', 'subscriptions', $subscription, shop: $lockedShop, newValues: [
                'plan_id' => $plan->getKey(),
                'status' => $status,
            ]);

            return $subscription->load(['plan.features', 'payments']);
        });
    }

    public function featureValue(Shop $shop, string $key): mixed
    {
        $subscription = $this->current($shop);
        $feature = $subscription->plan->features->firstWhere('feature_key', $key);

        return $feature?->value;
    }

    public function assertFeature(Shop $shop, string $key): void
    {
        if (! $this->hasFeatureAccess($shop, $key)) {
            throw new SubscriptionFeatureUnavailableException;
        }
    }

    public function assertLimit(Shop $shop, string $key, int $additionalUsage = 1): void
    {
        $subscription = $this->current($shop);
        if (! in_array($subscription->status, ['trial', 'active'], true)) {
            throw new HttpException(403, 'The current subscription does not allow this operation.');
        }
        $feature = $subscription->plan->features->firstWhere('feature_key', $key);
        $limit = $feature?->value;
        if (! is_numeric($limit)) {
            throw new HttpException(403, 'The current subscription does not define this limit.');
        }
        if ((int) $limit < 0) {
            return;
        }

        $usage = match ($key) {
            'products_limit' => $shop->products()->count(),
            'users_limit' => $shop->members()->where('status', 'active')->count(),
            'storage_limit' => DB::table('files')->where('shop_id', $shop->getKey())->whereNull('deleted_at')->sum('size'),
            'orders_limit' => $shop->orders()
                ->where('created_at', '>=', now()->startOfMonth())
                ->count() + DB::table('pos_sales')->where('shop_id', $shop->getKey())
                ->where('created_at', '>=', now()->startOfMonth())->count(),
            default => throw new \InvalidArgumentException('Unsupported subscription limit.'),
        };
        if ($usage + $additionalUsage > (int) $limit) {
            throw new HttpException(403, 'The current subscription limit has been reached.');
        }
    }

    public function hasFeatureAccess(Shop $shop, string $key): bool
    {
        $subscription = $this->current($shop);
        if (! in_array($subscription->status, ['trial', 'active'], true)) {
            return false;
        }
        $feature = $subscription->plan->features->firstWhere('feature_key', $key);

        return filter_var($feature?->value, FILTER_VALIDATE_BOOLEAN);
    }

    public function markPaymentPaid(SubscriptionPayment $payment, ?string $reference = null): SubscriptionPayment
    {
        return DB::transaction(function () use ($payment, $reference): SubscriptionPayment {
            $payment = SubscriptionPayment::query()->lockForUpdate()->findOrFail($payment->getKey());
            if ($payment->status !== 'pending') {
                throw ValidationException::withMessages([
                    'payment' => ['Only pending subscription payments can be verified.'],
                ]);
            }
            if (! filled($reference ?? $payment->reference)) {
                throw ValidationException::withMessages([
                    'reference' => ['A transaction reference is required before approving payment.'],
                ]);
            }
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($payment->subscription_id);
            if (in_array($subscription->status, ['cancelled', 'expired', 'suspended'], true)) {
                throw ValidationException::withMessages([
                    'payment' => ['A payment cannot reactivate a cancelled or expired subscription.'],
                ]);
            }

            $previousStatus = $subscription->status;
            $payment->forceFill([
                'status' => 'paid',
                'reference' => $reference ?? $payment->reference,
                'paid_at' => now(),
            ])->save();
            $subscription->forceFill([
                'status' => 'active',
                'starts_at' => $subscription->starts_at ?? now(),
                'trial_ends_at' => null,
                'ends_at' => $this->nextBillingDate($subscription->plan, now()),
                'next_billing_at' => $this->nextBillingDate($subscription->plan, now()),
            ])->save();
            $this->audit->record('subscription.changed', 'subscriptions', $subscription, shop: $subscription->shop, oldValues: [
                'status' => $previousStatus,
            ], newValues: [
                'status' => $subscription->status,
                'payment_id' => $payment->getKey(),
            ]);

            return $payment->refresh();
        });
    }

    public function revertPaymentVerification(SubscriptionPayment $payment, string $reason): SubscriptionPayment
    {
        return DB::transaction(function () use ($payment, $reason): SubscriptionPayment {
            $payment = SubscriptionPayment::query()->lockForUpdate()->findOrFail($payment->getKey());
            if ($payment->status !== 'paid') {
                throw ValidationException::withMessages([
                    'payment' => ['Only verified subscription payments can be reverted.'],
                ]);
            }

            $subscription = Subscription::query()->lockForUpdate()->findOrFail($payment->subscription_id);
            $previousPaymentStatus = $payment->status;
            $previousSubscriptionStatus = $subscription->status;
            $previousPaymentPaidAt = $payment->paid_at?->toISOString();

            $payment->forceFill([
                'status' => 'cancelled',
                'paid_at' => null,
            ])->save();

            $subscription->forceFill([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'ends_at' => now(),
            ])->save();
            $subscription->shop->forceFill(['subscription_cancellation_reason' => $reason])->save();

            $this->audit->record(
                'subscription.changed',
                'subscriptions',
                $subscription,
                shop: $subscription->shop,
                oldValues: [
                    'status' => $previousSubscriptionStatus,
                    'payment_status' => $previousPaymentStatus,
                    'payment_paid_at' => $previousPaymentPaidAt,
                ],
                newValues: [
                    'status' => $subscription->status,
                    'payment_status' => $payment->status,
                    'payment_id' => $payment->getKey(),
                    'cancellation_reason' => $reason,
                ],
            );

            return $payment->refresh();
        });
    }

    public function markPaymentFailed(SubscriptionPayment $payment): SubscriptionPayment
    {
        return DB::transaction(function () use ($payment): SubscriptionPayment {
            $payment = SubscriptionPayment::query()->lockForUpdate()->findOrFail($payment->getKey());
            if ($payment->status !== 'pending') {
                throw ValidationException::withMessages([
                    'payment' => ['Only pending subscription payments can be marked failed.'],
                ]);
            }
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($payment->subscription_id);
            if (in_array($subscription->status, ['cancelled', 'expired', 'suspended'], true)) {
                throw ValidationException::withMessages([
                    'payment' => ['A payment cannot change a cancelled or expired subscription.'],
                ]);
            }
            $previousStatus = $subscription->status;
            $payment->forceFill(['status' => 'failed'])->save();
            $subscription->forceFill(['status' => 'past_due'])->save();
            $this->audit->record('subscription.changed', 'subscriptions', $subscription, shop: $subscription->shop, oldValues: [
                'status' => $previousStatus,
            ], newValues: ['status' => $subscription->status, 'payment_id' => $payment->getKey()]);

            return $payment->refresh();
        });
    }

    public function cancel(Shop $shop): Subscription
    {
        return DB::transaction(function () use ($shop): Subscription {
            $subscription = $shop->subscriptions()
                ->whereIn('status', ['trial', 'active', 'past_due'])
                ->lockForUpdate()
                ->latest('id')
                ->firstOrFail();
            if ($subscription->plan->slug === 'free') {
                throw ValidationException::withMessages([
                    'subscription' => ['The Free plan does not need to be cancelled.'],
                ]);
            }
            $previousStatus = $subscription->status;
            $subscription->forceFill([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'ends_at' => now(),
            ])->save();
            $subscription->payments()->where('status', 'pending')->update(['status' => 'cancelled']);
            $this->audit->record('subscription.changed', 'subscriptions', $subscription, shop: $shop, oldValues: [
                'status' => $previousStatus,
            ], newValues: ['status' => $subscription->status]);

            return $subscription->load(['plan.features', 'payments']);
        });
    }

    public function setSuspended(Subscription $subscription, bool $suspended): Subscription
    {
        return DB::transaction(function () use ($subscription, $suspended): Subscription {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->getKey());
            $previousStatus = $subscription->status;
            if ($suspended) {
                if (! in_array($subscription->status, ['trial', 'active', 'past_due'], true)) {
                    throw ValidationException::withMessages([
                        'subscription' => ['Only current subscriptions can be suspended.'],
                    ]);
                }
                $subscription->forceFill(['status' => 'suspended'])->save();
            } else {
                if ($subscription->status !== 'suspended') {
                    throw ValidationException::withMessages([
                        'subscription' => ['Only suspended subscriptions can be reactivated.'],
                    ]);
                }
                $hasUnpaidCharge = $subscription->payments()->whereIn('status', ['pending', 'failed'])->exists();
                if ($hasUnpaidCharge && (float) $subscription->plan->price > 0) {
                    throw ValidationException::withMessages([
                        'subscription' => ['The outstanding payment must be verified before reactivation.'],
                    ]);
                }
                $now = now();
                $nextBilling = $this->nextBillingDate($subscription->plan, $now);
                $subscription->forceFill([
                    'status' => 'active',
                    'starts_at' => $subscription->starts_at ?? $now,
                    'ends_at' => $nextBilling,
                    'next_billing_at' => $nextBilling,
                ])->save();
            }
            $this->audit->record('subscription.changed', 'subscriptions', $subscription, shop: $subscription->shop, oldValues: [
                'status' => $previousStatus,
            ], newValues: ['status' => $subscription->status]);

            return $subscription->load(['plan.features', 'payments']);
        });
    }

    /** @param array<string, mixed> $features */
    private function syncFeatures(SubscriptionPlan $plan, array $features): void
    {
        foreach ($features as $key => $value) {
            $plan->features()->updateOrCreate(
                ['feature_key' => $key],
                ['value' => $value],
            );
        }
        $plan->features()->whereNotIn('feature_key', array_keys($features))->delete();
    }

    private function freeSubscription(Shop $shop): Subscription
    {
        return DB::transaction(function () use ($shop): Subscription {
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($shop->getKey());
            $existing = $lockedShop->subscriptions()->whereIn('status', ['trial', 'active', 'past_due'])
                ->lockForUpdate()->latest('id')->first();
            if ($existing) {
                return $existing->load(['plan.features', 'payments']);
            }

            $plan = SubscriptionPlan::query()->available()->with('features')->where('slug', 'free')->firstOrFail();

            return $lockedShop->subscriptions()->create([
                'subscription_plan_id' => $plan->getKey(),
                'status' => 'active',
                'starts_at' => now(),
            ])->load(['plan.features', 'payments']);
        });
    }

    private function nextBillingDate(SubscriptionPlan $plan, Carbon $from): Carbon
    {
        return $plan->billing_interval === 'yearly' ? $from->copy()->addYear() : $from->copy()->addMonth();
    }
}
