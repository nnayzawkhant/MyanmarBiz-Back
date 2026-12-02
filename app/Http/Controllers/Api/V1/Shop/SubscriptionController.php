<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Subscription\SubscribeRequest;
use App\Http\Responses\ApiResponse;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\Subscription\SubscriptionService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly SubscriptionService $subscriptions,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        $this->authorizeShopOwner($request, $shop);

        return ApiResponse::success('Current subscription retrieved successfully.', [
            'subscription' => $this->subscriptionData($this->subscriptions->current($shop)),
        ]);
    }

    public function plans(Request $request): JsonResponse
    {
        $this->authorizeShopOwner($request, $this->tenantContext->currentShop());

        return ApiResponse::success('Subscription plans retrieved successfully.', [
            'plans' => $this->subscriptions->plans()->map(
                fn (SubscriptionPlan $plan): array => $this->planData($plan),
            )->all(),
            'payment_methods' => collect(config('platform_billing.payment_methods', []))
                ->filter(fn (array $method): bool => filled($method['account_name'] ?? null)
                    && filled($method['account_number'] ?? null))
                ->values()
                ->all(),
        ]);
    }

    public function subscribe(SubscribeRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        $this->authorizeShopOwner($request, $shop);
        $subscription = $this->subscriptions->subscribe($shop, $request->validated());

        return ApiResponse::success('Subscription created successfully.', [
            'subscription' => $this->subscriptionData($subscription),
        ], status: 201);
    }

    public function cancel(Request $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        $this->authorizeShopOwner($request, $shop);
        $subscription = $this->subscriptions->cancel($shop);

        return ApiResponse::success('Subscription cancelled successfully.', [
            'subscription' => $this->subscriptionData($subscription),
        ]);
    }

    private function authorizeShopOwner(Request $request, Shop $shop): void
    {
        abort_unless(
            $request->user()?->hasRole('shop-owner', $shop)
                && $request->user()->hasPermission('shop.subscriptions.view', $shop),
            403,
        );
    }

    /** @return array<string, mixed> */
    private function subscriptionData(Subscription $subscription): array
    {
        $subscription->loadMissing(['plan.features', 'payments']);

        return [
            'id' => $subscription->getKey(),
            'status' => $subscription->status,
            'trial_ends_at' => $subscription->trial_ends_at?->toISOString(),
            'starts_at' => $subscription->starts_at?->toISOString(),
            'ends_at' => $subscription->ends_at?->toISOString(),
            'next_billing_at' => $subscription->next_billing_at?->toISOString(),
            'cancelled_at' => $subscription->cancelled_at?->toISOString(),
            'platform_cancellation_reason' => $subscription->shop->subscription_cancellation_reason,
            'plan' => $this->planData($subscription->plan),
            'payments' => $subscription->payments->map(static fn ($payment): array => [
                'id' => $payment->getKey(),
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'status' => $payment->status,
                'method' => $payment->method,
                'reference' => $payment->reference,
                'paid_at' => $payment->paid_at?->toISOString(),
                'created_at' => $payment->created_at?->toISOString(),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function planData(SubscriptionPlan $plan): array
    {
        return [
            'id' => $plan->getKey(),
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'price' => $plan->price,
            'currency' => $plan->currency,
            'billing_interval' => $plan->billing_interval,
            'trial_days' => $plan->trial_days,
            'features' => $plan->features->mapWithKeys(
                static fn ($feature): array => [$feature->feature_key => $feature->value],
            )->all(),
        ];
    }
}
