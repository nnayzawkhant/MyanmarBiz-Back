<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Subscription\PlanRequest;
use App\Http\Requests\Api\V1\Subscription\RevertSubscriptionPaymentRequest;
use App\Http\Requests\Api\V1\Subscription\SubscriptionPaymentRequest;
use App\Http\Responses\ApiResponse;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function plans(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.plans.manage');

        return ApiResponse::success('Subscription plans retrieved successfully.', [
            'plans' => $this->subscriptions->plans(activeOnly: false)
                ->map(fn (SubscriptionPlan $plan): array => $this->planData($plan))
                ->all(),
        ]);
    }

    public function storePlan(PlanRequest $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.plans.manage');
        $plan = $this->subscriptions->createPlan($request->validated());

        return ApiResponse::success('Subscription plan created successfully.', [
            'plan' => $this->planData($plan),
        ], status: 201);
    }

    public function updatePlan(PlanRequest $request, SubscriptionPlan $plan): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.plans.manage');
        $plan = $this->subscriptions->updatePlan($plan, $request->validated());

        return ApiResponse::success('Subscription plan updated successfully.', [
            'plan' => $this->planData($plan),
        ]);
    }

    public function destroyPlan(Request $request, SubscriptionPlan $plan): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.plans.manage');
        $this->subscriptions->deletePlan($plan);

        return ApiResponse::success('Subscription plan deleted successfully.');
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.subscriptions.manage');
        $subscriptions = Subscription::query()
            ->with(['shop:id,name,slug', 'plan:id,name,slug'])
            ->when($request->query('status'), fn ($builder, $status) => $builder->where('status', $status))
            ->when($request->query('shop_id'), fn ($builder, $shopId) => $builder->where('shop_id', $shopId))
            ->latest('id')
            ->paginate(min(max((int) $request->query('per_page', 20), 1), 100));

        return ApiResponse::paginated(
            'Subscriptions retrieved successfully.',
            $subscriptions,
            static fn (Subscription $subscription): array => [
                'id' => $subscription->getKey(),
                'shop_id' => $subscription->shop_id,
                'shop_name' => $subscription->shop->name,
                'plan_id' => $subscription->subscription_plan_id,
                'plan_name' => $subscription->plan->name,
                'status' => $subscription->status,
                'trial_ends_at' => $subscription->trial_ends_at?->toISOString(),
                'starts_at' => $subscription->starts_at?->toISOString(),
                'ends_at' => $subscription->ends_at?->toISOString(),
                'next_billing_at' => $subscription->next_billing_at?->toISOString(),
                'cancelled_at' => $subscription->cancelled_at?->toISOString(),
            ],
        );
    }

    public function suspendSubscription(Request $request, Subscription $subscription): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.subscriptions.manage');
        $subscription = $this->subscriptions->setSuspended($subscription, true);

        return ApiResponse::success('Subscription suspended successfully.', [
            'subscription' => ['id' => $subscription->getKey(), 'status' => $subscription->status],
        ]);
    }

    public function activateSubscription(Request $request, Subscription $subscription): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.subscriptions.manage');
        $subscription = $this->subscriptions->setSuspended($subscription, false);

        return ApiResponse::success('Subscription activated successfully.', [
            'subscription' => ['id' => $subscription->getKey(), 'status' => $subscription->status],
        ]);
    }

    public function payments(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.subscriptions.manage');
        $query = SubscriptionPayment::query()
            ->with(['shop:id,name,slug', 'subscription.plan:id,name'])
            ->when($request->query('status'), fn ($builder, $status) => $builder->where('status', $status))
            ->latest('id');
        $payments = $query->paginate(min(max((int) $request->query('per_page', 20), 1), 100));

        return ApiResponse::paginated(
            'Subscription payments retrieved successfully.',
            $payments,
            static fn (SubscriptionPayment $payment): array => [
                'id' => $payment->getKey(),
                'shop_id' => $payment->shop_id,
                'shop_name' => $payment->shop->name,
                'subscription_id' => $payment->subscription_id,
                'plan' => $payment->subscription->plan->name,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'status' => $payment->status,
                'method' => $payment->method,
                'reference' => $payment->reference,
                'paid_at' => $payment->paid_at?->toISOString(),
                'created_at' => $payment->created_at?->toISOString(),
            ],
        );
    }

    public function verifyPayment(SubscriptionPaymentRequest $request, SubscriptionPayment $payment): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.subscriptions.manage');
        $payment = $this->subscriptions->markPaymentPaid($payment, $request->validated('reference'));

        return ApiResponse::success('Subscription payment verified successfully.', [
            'payment' => ['id' => $payment->getKey(), 'status' => $payment->status],
        ]);
    }

    public function revertPaymentVerification(RevertSubscriptionPaymentRequest $request, SubscriptionPayment $payment): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.subscriptions.manage');
        $payment = $this->subscriptions->revertPaymentVerification($payment, $request->validated('reason'));

        return ApiResponse::success('Subscription payment verification reverted successfully.', [
            'payment' => ['id' => $payment->getKey(), 'status' => $payment->status],
        ]);
    }

    public function failPayment(Request $request, SubscriptionPayment $payment): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.subscriptions.manage');
        $payment = $this->subscriptions->markPaymentFailed($payment);

        return ApiResponse::success('Subscription payment marked as failed.', [
            'payment' => ['id' => $payment->getKey(), 'status' => $payment->status],
        ]);
    }

    private function authorizePlatform(Request $request, string $permission): void
    {
        abort_unless(
            $request->user()?->hasRole('platform-owner')
                && $request->user()->hasPermission($permission),
            403,
        );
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
            'is_active' => $plan->is_active,
            'sort_order' => $plan->sort_order,
            'features' => $plan->features->mapWithKeys(
                static fn ($feature): array => [$feature->feature_key => $feature->value],
            )->all(),
        ];
    }
}
