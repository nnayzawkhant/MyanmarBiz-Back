<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        config(['platform_billing.payment_methods' => [[
            'code' => 'kbzpay',
            'name' => 'KBZPay',
            'account_name' => 'Test Account',
            'account_number' => '09940000000',
        ]]]);
        $this->seed();
    }

    public function test_platform_owner_can_manage_database_defined_plans_and_features(): void
    {
        [$admin, $token] = $this->makePlatformOwner();
        $created = $this->withToken($token)->postJson('/api/v1/platform/plans', [
            'name' => 'Custom',
            'slug' => 'custom',
            'description' => 'Custom tier',
            'price' => '123.45',
            'currency' => 'MMK',
            'billing_interval' => 'monthly',
            'trial_days' => 3,
            'features' => [
                'products_limit' => 7,
                'custom_widget' => true,
                'pos' => false,
            ],
        ])->assertCreated()
            ->assertJsonPath('data.plan.features.custom_widget', true)
            ->assertJsonPath('data.plan.features.products_limit', 7);
        $planId = $created->json('data.plan.id');

        $this->getJson('/api/v1/platform/plans')
            ->assertOk()
            ->assertJsonPath('data.plans.0.slug', 'free');
        $this->withToken($token)->putJson("/api/v1/platform/plans/{$planId}", [
            'name' => 'Custom Updated',
            'slug' => 'custom-updated',
            'price' => '200.00',
            'features' => ['custom_widget' => false, 'products_limit' => 9],
        ])->assertOk()
            ->assertJsonPath('data.plan.features.custom_widget', false)
            ->assertJsonPath('data.plan.features.pos', null);

        $this->withToken($token)->deleteJson("/api/v1/platform/plans/{$planId}")
            ->assertOk();
        $this->assertSoftDeleted('subscription_plans', ['id' => $planId]);

        $shopOwner = User::factory()->create();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($shopOwner->createToken('not-platform')->plainTextToken)
            ->postJson('/api/v1/platform/plans', [
                'name' => 'Forbidden',
                'slug' => 'forbidden',
                'price' => '1.00',
                'features' => ['pos' => true],
            ])->assertForbidden();
        $this->assertNotNull($admin->fresh());
    }

    public function test_shop_can_start_trial_and_platform_verification_activates_paid_subscription(): void
    {
        [$shop, $host, $ownerToken] = $this->makeShopOwner('subscriptions-trial');
        $plans = $this->withToken($ownerToken)->getJson("http://{$host}/api/v1/shop/subscription/plans")
            ->assertOk()
            ->assertJsonPath('data.plans.1.slug', 'starter')
            ->assertJsonPath('data.payment_methods.0.code', 'kbzpay')
            ->assertJsonPath('data.payment_methods.0.account_number', '09940000000');
        $starterId = $plans->json('data.plans.1.id');

        $response = $this->withToken($ownerToken)->postJson("http://{$host}/api/v1/shop/subscription/subscribe", [
            'plan_id' => $starterId,
            'payment_method' => 'kbzpay',
            'payment_reference' => 'TRANSFER-001',
            'status' => 'active',
            'paid' => true,
        ])->assertCreated()
            ->assertJsonPath('data.subscription.status', 'trial')
            ->assertJsonPath('data.subscription.plan.features.pos', true)
            ->assertJsonPath('data.subscription.payments.0.status', 'pending');
        $subscriptionId = $response->json('data.subscription.id');
        $paymentId = $response->json('data.subscription.payments.0.id');

        $this->getJson("http://{$host}/api/v1/shop/subscription")
            ->assertOk()
            ->assertJsonPath('data.subscription.id', $subscriptionId);
        $this->withToken($ownerToken)->getJson("http://{$host}/api/v1/shop/pos/sessions/current")
            ->assertOk();

        [$platform, $platformToken] = $this->makePlatformOwner();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($platformToken)->postJson("/api/v1/platform/subscription-payments/{$paymentId}/verify", [
            'reference' => 'VERIFIED-001',
        ])->assertOk()
            ->assertJsonPath('data.payment.status', 'paid');
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscriptionId,
            'shop_id' => $shop->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $paymentId,
            'shop_id' => $shop->id,
            'status' => 'paid',
            'reference' => 'VERIFIED-001',
        ]);
        $this->withToken($platformToken)->postJson("/api/v1/platform/subscriptions/{$subscriptionId}/suspend")
            ->assertOk()
            ->assertJsonPath('data.subscription.status', 'suspended');
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->getJson("http://{$host}/api/v1/shop/pos/sessions/current")
            ->assertForbidden();

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($platformToken)->postJson("/api/v1/platform/subscriptions/{$subscriptionId}/activate")
            ->assertOk()
            ->assertJsonPath('data.subscription.status', 'active');
        $this->assertNotNull($platform);
    }

    public function test_feature_and_product_limits_are_enforced_using_current_plan_values(): void
    {
        [$shop, $host, $token] = $this->makeShopOwner('subscriptions-limits');
        $platformPlan = SubscriptionPlan::query()->create([
            'name' => 'One Product',
            'slug' => 'one-product-'.$shop->id,
            'price' => '0.00',
            'currency' => 'MMK',
            'billing_interval' => 'monthly',
            'trial_days' => 0,
            'is_active' => true,
        ]);
        $platformPlan->features()->createMany([
            ['feature_key' => 'products_limit', 'value' => 1],
            ['feature_key' => 'users_limit', 'value' => 1],
            ['feature_key' => 'storage_limit', 'value' => 1024],
            ['feature_key' => 'orders_limit', 'value' => 10],
            ['feature_key' => 'pos', 'value' => false],
            ['feature_key' => 'crm', 'value' => true],
            ['feature_key' => 'reports', 'value' => true],
            ['feature_key' => 'custom_domain', 'value' => false],
            ['feature_key' => 'advanced_reports', 'value' => false],
            ['feature_key' => 'experimental_feature', 'value' => true],
        ]);
        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/subscription/subscribe", [
            'plan_id' => $platformPlan->id,
        ])->assertCreated()
            ->assertJsonPath('data.subscription.status', 'active');

        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/products", [
            'name' => 'First product',
            'sku' => 'FIRST-001',
            'selling_price' => '10.00',
        ])->assertCreated();
        $this->postJson("http://{$host}/api/v1/shop/products", [
            'name' => 'Second product',
            'sku' => 'SECOND-001',
            'selling_price' => '10.00',
        ])->assertForbidden();
        $this->getJson("http://{$host}/api/v1/shop/pos/sessions/current")
            ->assertForbidden()
            ->assertJsonPath('message', 'This feature is not included in your current plan. Upgrade your plan to use it.');
        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/domains", [
            'domain' => 'store.example.com',
        ])->assertForbidden();
        $this->getJson("http://{$host}/api/v1/shop/reports/sales?period=today")
            ->assertOk();
        $this->getJson("http://{$host}/api/v1/shop/reports/profit-loss?period=today")
            ->assertForbidden();
        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/reports/exports", [
            'report' => 'products',
            'format' => 'csv',
            'period' => 'this_month',
        ])->assertForbidden();

        $this->assertSame(1, Product::query()->where('shop_id', $shop->id)->count());
        $this->assertSame(true, app(SubscriptionService::class)
            ->featureValue($shop, 'experimental_feature'));
    }

    public function test_subscription_cancellation_and_foreign_shop_payment_access_are_isolated(): void
    {
        [$shopA, $hostA, $tokenA] = $this->makeShopOwner('subscription-a');
        [$shopB, $hostB, $tokenB] = $this->makeShopOwner('subscription-b');
        $free = SubscriptionPlan::query()->where('slug', 'free')->firstOrFail();
        $subscriptionB = $shopB->subscriptions()->create([
            'subscription_plan_id' => $free->id,
            'status' => 'active',
            'starts_at' => now(),
        ]);

        $this->withToken($tokenA)->getJson("http://{$hostB}/api/v1/shop/subscription")
            ->assertForbidden();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)->postJson("http://{$hostA}/api/v1/shop/subscription/subscribe", [
            'plan_id' => SubscriptionPlan::query()->where('slug', 'starter')->value('id'),
            'payment_method' => 'kbzpay',
            'payment_reference' => 'CANCEL-REF-001',
        ])->assertCreated()
            ->assertJsonPath('data.subscription.payments.0.status', 'pending');
        $this->withToken($tokenA)->postJson("http://{$hostA}/api/v1/shop/subscription/cancel")
            ->assertOk()
            ->assertJsonPath('data.subscription.status', 'cancelled');
        $this->assertDatabaseHas('subscription_payments', [
            'shop_id' => $shopA->id,
            'reference' => 'CANCEL-REF-001',
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('shops', [
            'id' => $shopA->id,
        ]);

        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscriptionB->id,
            'shop_id' => $shopB->id,
            'status' => 'active',
        ]);
        $this->assertNotSame($tokenA, $tokenB);
    }

    public function test_shop_can_upgrade_from_the_automatically_assigned_free_plan(): void
    {
        [$shop, $host, $token] = $this->makeShopOwner('subscription-free-upgrade');
        $free = SubscriptionPlan::query()->where('slug', 'free')->firstOrFail();
        $starter = SubscriptionPlan::query()->where('slug', 'starter')->firstOrFail();

        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/subscription")
            ->assertOk()
            ->assertJsonPath('data.subscription.plan.slug', 'free');

        $freeSubscription = $shop->subscriptions()
            ->where('subscription_plan_id', $free->id)
            ->firstOrFail();
        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/subscription/subscribe", [
            'plan_id' => $starter->id,
            'payment_method' => 'kbzpay',
            'payment_reference' => 'DEMO-REF-001',
        ])->assertCreated()
            ->assertJsonPath('data.subscription.plan.slug', 'starter')
            ->assertJsonPath('data.subscription.status', 'trial')
            ->assertJsonPath('data.subscription.payments.0.status', 'pending')
            ->assertJsonPath('data.subscription.payments.0.reference', 'DEMO-REF-001');

        $this->assertDatabaseHas('subscriptions', [
            'id' => $freeSubscription->id,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'shop_id' => $shop->id,
            'subscription_plan_id' => $starter->id,
            'status' => 'trial',
        ]);
    }

    public function test_paid_plan_requires_a_configured_payment_method_and_transaction_reference(): void
    {
        [, $host, $token] = $this->makeShopOwner('subscription-payment-validation');
        $starterId = SubscriptionPlan::query()->where('slug', 'starter')->value('id');

        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/subscription/subscribe", [
            'plan_id' => $starterId,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_method', 'payment_reference']);

        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/subscription/subscribe", [
            'plan_id' => $starterId,
            'payment_method' => 'bank_transfer',
            'payment_reference' => 'UNSUPPORTED-001',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_method']);
    }

    public function test_platform_cannot_approve_a_paid_plan_without_a_transaction_reference(): void
    {
        [, $host, $ownerToken] = $this->makeShopOwner('subscription-missing-payment-reference');
        $response = $this->withToken($ownerToken)->postJson("http://{$host}/api/v1/shop/subscription/subscribe", [
            'plan_id' => SubscriptionPlan::query()->where('slug', 'starter')->value('id'),
            'payment_method' => 'kbzpay',
            'payment_reference' => 'SHOP-REFERENCE-001',
        ])->assertCreated();
        $paymentId = $response->json('data.subscription.payments.0.id');
        SubscriptionPayment::query()->whereKey($paymentId)->update(['reference' => null]);
        [, $platformToken] = $this->makePlatformOwner();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();

        $this->withToken($platformToken)->postJson("/api/v1/platform/subscription-payments/{$paymentId}/verify")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reference']);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $paymentId,
            'status' => 'pending',
        ]);
    }

    public function test_platform_can_revert_a_confirmed_payment_and_paid_access_is_removed(): void
    {
        [$shop, $host, $ownerToken] = $this->makeShopOwner('subscription-payment-revert');
        $subscriptionResponse = $this->withToken($ownerToken)->postJson("http://{$host}/api/v1/shop/subscription/subscribe", [
            'plan_id' => SubscriptionPlan::query()->where('slug', 'starter')->value('id'),
            'payment_method' => 'kbzpay',
            'payment_reference' => 'REVERT-REF-001',
        ])->assertCreated();
        $paymentId = $subscriptionResponse->json('data.subscription.payments.0.id');
        $subscriptionId = $subscriptionResponse->json('data.subscription.id');
        [, $platformToken] = $this->makePlatformOwner();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();

        $this->withToken($platformToken)->postJson("/api/v1/platform/subscription-payments/{$paymentId}/verify")
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'paid');
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($platformToken)->postJson("/api/v1/platform/subscription-payments/{$paymentId}/revert-verification", [
            'reason' => 'Payment was confirmed by mistake.',
        ])
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'cancelled');

        $this->assertDatabaseHas('subscription_payments', [
            'id' => $paymentId,
            'status' => 'cancelled',
            'reference' => 'REVERT-REF-001',
            'paid_at' => null,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscriptionId,
            'shop_id' => $shop->id,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('shops', [
            'id' => $shop->id,
            'subscription_cancellation_reason' => 'Payment was confirmed by mistake.',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'subscription.changed',
            'module' => 'subscriptions',
            'entity_id' => $subscriptionId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'subscription.changed',
            'module' => 'subscriptions',
            'new_values->cancellation_reason' => 'Payment was confirmed by mistake.',
        ]);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->getJson("http://{$host}/api/v1/shop/pos/sessions/current")
            ->assertForbidden();

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->getJson("http://{$host}/api/v1/shop/subscription")
            ->assertOk()
            ->assertJsonPath('data.subscription.plan.slug', 'free')
            ->assertJsonPath('data.subscription.platform_cancellation_reason', 'Payment was confirmed by mistake.');

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->postJson("http://{$host}/api/v1/shop/subscription/subscribe", [
            'plan_id' => SubscriptionPlan::query()->where('slug', 'starter')->value('id'),
            'payment_method' => 'kbzpay',
            'payment_reference' => 'REAPPLY-REF-002',
        ])->assertCreated()
            ->assertJsonPath('data.subscription.status', 'trial')
            ->assertJsonPath('data.subscription.payments.0.status', 'pending')
            ->assertJsonPath('data.subscription.payments.0.reference', 'REAPPLY-REF-002');
        $this->assertDatabaseHas('shops', [
            'id' => $shop->id,
            'subscription_cancellation_reason' => null,
        ]);
    }

    public function test_platform_cannot_revert_an_unconfirmed_payment(): void
    {
        [, $host, $ownerToken] = $this->makeShopOwner('subscription-payment-revert-pending');
        $subscriptionResponse = $this->withToken($ownerToken)->postJson("http://{$host}/api/v1/shop/subscription/subscribe", [
            'plan_id' => SubscriptionPlan::query()->where('slug', 'starter')->value('id'),
            'payment_method' => 'kbzpay',
            'payment_reference' => 'PENDING-REF-001',
        ])->assertCreated();
        $paymentId = $subscriptionResponse->json('data.subscription.payments.0.id');
        [, $platformToken] = $this->makePlatformOwner();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();

        $this->withToken($platformToken)->postJson("/api/v1/platform/subscription-payments/{$paymentId}/revert-verification")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($platformToken)->postJson("/api/v1/platform/subscription-payments/{$paymentId}/revert-verification", [
            'reason' => 'Wrong payment',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment']);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $paymentId,
            'status' => 'pending',
        ]);
    }

    /** @return array{User, string} */
    private function makePlatformOwner(): array
    {
        $user = User::factory()->create();
        $role = Role::query()->where('slug', 'platform-owner')->firstOrFail();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'shop_id' => null,
        ]);

        return [$user, $user->createToken('platform-owner')->plainTextToken];
    }

    /** @return array{Shop, string, string} */
    private function makeShopOwner(string $prefix): array
    {
        $owner = User::factory()->create();
        $shop = Shop::factory()->active()->create(['owner_id' => $owner->id]);
        $shop->members()->create([
            'user_id' => $owner->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::query()->create([
            'user_id' => $owner->id,
            'role_id' => Role::query()->where('slug', 'shop-owner')->value('id'),
            'shop_id' => $shop->id,
        ]);
        $host = $prefix.'-'.$shop->id.'.myanmarbiz.com';
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => $host,
            'type' => 'subdomain',
        ]);

        return [$shop, $host, $owner->createToken('shop-owner', ['api'])->plainTextToken];
    }
}
