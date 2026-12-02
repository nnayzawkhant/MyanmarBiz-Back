<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Shop;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Subscription\SubscriptionService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\LocalStorefrontSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class LocalStorefrontSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'admin.platform_owner.name' => null,
            'admin.platform_owner.email' => null,
            'admin.platform_owner.password' => null,
        ]);
    }

    public function test_database_seeder_creates_local_demo_accounts_with_password_password(): void
    {
        app()->detectEnvironment(fn (): string => 'local');

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $accounts = [
            'demo-platform-owner@local.myanmarbiz.test' => 'platform-owner',
            'demo-owner@local.myanmarbiz.test' => 'shop-owner',
            'demo-customer@local.myanmarbiz.test' => 'customer',
        ];

        foreach ($accounts as $email => $role) {
            $user = User::query()->where('email', $email)->sole();

            $this->assertTrue(Hash::check('password', $user->password));
            $this->assertDatabaseHas('roles', ['slug' => $role]);
        }

        $this->assertDatabaseCount('users', 11);
        $this->assertDatabaseCount('shops', 5);
        $this->assertDatabaseCount('customers', 252);
        $this->assertDatabaseCount('shop_customers', 252);
        $this->assertDatabaseCount('products', 1252);
        $this->assertDatabaseCount('orders', 302);
        $this->assertDatabaseCount('pos_sales', 301);
        $this->assertDatabaseCount('expenses', 121);
        $this->assertDatabaseCount('product_reviews', 100);
        $this->assertDatabaseCount('wishlist_items', 100);
        $this->assertDatabaseCount('carts', 100);
        $this->assertDatabaseCount('user_roles', 11);
        $this->assertDatabaseCount('shop_domains', 6);

        $localShops = [
            'demo-shop.localhost' => 'local-demo-shop',
            'fashion-shop.localhost' => 'fashion-demo-shop',
            'grocery-shop.localhost' => 'grocery-demo-shop',
            'beauty-shop.localhost' => 'beauty-demo-shop',
            'tech-shop.localhost' => 'tech-demo-shop',
        ];
        foreach ($localShops as $host => $slug) {
            $shop = Shop::query()->where('slug', $slug)->sole();
            $this->assertDatabaseHas('shop_domains', [
                'shop_id' => $shop->id,
                'domain' => $host,
                'status' => 'active',
            ]);
            $this->getJson("http://{$host}/api/v1/domain/resolve")
                ->assertOk()
                ->assertJsonPath('data.tenant.type', 'shop')
                ->assertJsonPath('data.shop.id', $shop->id);
        }

        $shop = Shop::query()->where('slug', 'local-demo-shop')->sole();
        $owner = User::query()->where('email', 'demo-owner@local.myanmarbiz.test')->sole();
        $platformOwner = User::query()->where('email', 'demo-platform-owner@local.myanmarbiz.test')->sole();
        $customer = User::query()->where('email', 'demo-customer@local.myanmarbiz.test')->sole();

        $this->assertTrue($owner->hasRole('shop-owner', $shop));
        $this->assertTrue($owner->hasPermission('shop.products.view', $shop));
        $this->assertTrue($platformOwner->hasRole('platform-owner'));
        $this->assertTrue($platformOwner->hasPermission('platform.shops.view'));
        $this->assertTrue($customer->customerProfile()->exists());
        $this->assertTrue($customer->hasRole('customer'));

        $businessPlan = SubscriptionPlan::query()->where('slug', 'business')->firstOrFail();
        $this->assertDatabaseHas('subscriptions', [
            'shop_id' => $shop->id,
            'status' => 'active',
            'subscription_plan_id' => $businessPlan->id,
        ]);
        foreach (['pos', 'crm', 'reports', 'advanced_reports'] as $feature) {
            $this->assertTrue(app(SubscriptionService::class)->hasFeatureAccess($shop, $feature));
        }
        $this->assertDatabaseHas('pos_sessions', [
            'shop_id' => $shop->id,
            'user_id' => User::query()->where('email', 'demo-cashier@local.myanmarbiz.test')->value('id'),
            'status' => 'open',
        ]);
        $this->assertDatabaseHas('orders', ['shop_id' => $shop->id, 'order_number' => 'DEMO-ORDER-0001']);
        $this->assertDatabaseHas('discounts', [
            'shop_id' => $shop->id,
            'code' => 'DEMO10',
            'name' => 'Demo 10% off',
            'type' => 'percentage',
        ]);
        $this->assertDatabaseHas('discounts', [
            'shop_id' => $shop->id,
            'code' => 'DEMO500',
            'name' => 'Demo MMK 500 off',
            'type' => 'fixed',
        ]);
        $this->assertDatabaseHas('discounts', [
            'shop_id' => $shop->id,
            'code' => 'DEMO15',
            'name' => 'Demo 15% promotion',
            'type' => 'percentage',
        ]);
        $this->assertDatabaseHas('expenses', ['shop_id' => $shop->id, 'title' => 'Local demo packaging supplies']);
        $this->assertDatabaseHas('shop_settings', [
            'shop_id' => $shop->id,
            'key' => 'checkout.payment_options',
            'type' => 'json',
        ]);
        $this->assertDatabaseHas('inventories', [
            'shop_id' => $shop->id,
            'product_id' => Product::query()->where('slug', 'cotton-tote-bag')->value('id'),
            'quantity' => '19.000',
        ]);
        $this->assertDatabaseHas('inventories', [
            'shop_id' => $shop->id,
            'product_id' => Product::query()->where('slug', 'woven-everyday-scarf')->value('id'),
            'quantity' => '20.000',
            'reserved_quantity' => '1.000',
        ]);

        $ownerToken = $owner->createToken('local-demo-test', ['api'])->plainTextToken;
        $this->withToken($ownerToken)->getJson('http://demo-shop.localhost/api/v1/shop/customers/summary')->assertOk();
        $this->withToken($ownerToken)->getJson('http://demo-shop.localhost/api/v1/shop/pos/sessions/current')->assertOk();
        $this->withToken($ownerToken)->getJson('http://demo-shop.localhost/api/v1/shop/reports/categories?period=this_month')->assertOk();
    }

    public function test_local_storefront_seeder_rejects_non_local_environments(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('can only run when APP_ENV=local');

        app(LocalStorefrontSeeder::class)->run();
    }
}
