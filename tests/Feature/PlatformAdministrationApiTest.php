<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\ShopDomain;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformAdministrationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        $this->seed();
    }

    public function test_platform_owner_can_view_dashboard_and_manage_shop_lifecycle(): void
    {
        [$platformOwner, $token] = $this->makePlatformOwner();
        [$shop, $shopOwner] = $this->makeShopOwner();
        $customer = Customer::query()->create();
        $shopCustomer = ShopCustomer::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $customer->id,
            'customer_code' => 'DASH-CUS-'.$shop->id,
            'name' => 'Dashboard customer',
            'status' => 'active',
        ]);
        $order = Order::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $customer->id,
            'shop_customer_id' => $shopCustomer->id,
            'order_number' => 'DASH-ORDER-'.$shop->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'currency' => $shop->currency,
            'subtotal' => '12500.00',
            'discount_total' => '0.00',
            'shipping_fee' => '0.00',
            'tax_total' => '0.00',
            'total' => '12500.00',
            'shipping_address' => ['line' => 'Dashboard test'],
            'customer_name' => 'Dashboard customer',
            'placed_at' => now(),
        ]);
        AuditLog::query()->create([
            'user_id' => $platformOwner->id,
            'shop_id' => $shop->id,
            'action' => 'shop.status_updated',
            'module' => 'shops',
        ]);
        AuditLog::query()->create([
            'user_id' => $shopOwner->id,
            'shop_id' => $shop->id,
            'action' => 'product.created',
            'module' => 'products',
        ]);

        $this->withToken($token)->getJson('/api/v1/platform/dashboard')
            ->assertOk()
            ->assertJsonPath('data.shops.total', 1)
            ->assertJsonPath('data.shops.pending', 1)
            ->assertJsonPath('data.recent_shops.0.id', $shop->id)
            ->assertJsonPath('data.recent_shops.0.name', $shop->name)
            ->assertJsonMissingPath('data.orders')
            ->assertJsonMissingPath('data.revenue')
            ->assertJsonMissingPath('data.top_shops')
            ->assertJsonMissingPath('data.recent_orders')
            ->assertJsonPath('data.recent_activities.0.action', 'shop.status_updated')
            ->assertJsonCount(1, 'data.recent_activities')
            ->assertJsonCount(12, 'data.shop_growth.values')
            ->assertDontSee($order->order_number)
            ->assertDontSee('Dashboard customer');

        $this->withToken($token)->getJson('/api/v1/platform/reports/overview?from='.today()->toDateString().'&to='.today()->toDateString())
            ->assertOk()
            ->assertJsonMissingPath('data.orders')
            ->assertJsonMissingPath('data.gross_sales');

        $this->withToken($token)->postJson("/api/v1/platform/shops/{$shop->id}/activate")
            ->assertOk()
            ->assertJsonPath('data.shop.status', 'active');
        $this->withToken($token)->postJson("/api/v1/platform/shops/{$shop->id}/suspend")
            ->assertOk()
            ->assertJsonPath('data.shop.status', 'suspended');
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $platformOwner->id,
            'shop_id' => $shop->id,
            'action' => 'shop.status_updated',
        ]);
    }

    public function test_shop_owner_is_denied_platform_endpoints_and_platform_owner_is_not_a_customer(): void
    {
        [, , $shopToken] = $this->makeShopOwner();
        [$platformOwner, $platformToken] = $this->makePlatformOwner();

        $this->withToken($shopToken)->getJson('/api/v1/platform/dashboard')->assertForbidden();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($shopToken)->getJson('/api/v1/platform/shops')->assertForbidden();

        $this->assertFalse($platformOwner->hasRole('customer'));
        $this->assertFalse($platformOwner->hasPermission('customer.cart.manage'));
        $this->assertTrue($platformOwner->hasRole('platform-owner'));

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($platformToken)->getJson('/api/v1/platform/shops')->assertOk();
    }

    public function test_platform_owner_can_manage_system_settings_roles_and_permissions(): void
    {
        [, $token] = $this->makePlatformOwner();

        $this->withToken($token)->putJson('/api/v1/platform/settings', [
            'settings' => [
                ['key' => 'maintenance_mode', 'value' => true, 'type' => 'boolean'],
                ['key' => 'max_upload_size', 'value' => 25, 'type' => 'integer'],
            ],
        ])->assertOk()
            ->assertJsonPath('data.settings.0.key', 'maintenance_mode');

        $permission = $this->withToken($token)->postJson('/api/v1/platform/permissions', [
            'name' => 'Custom review',
            'slug' => 'custom.reviews.manage',
            'module' => 'custom',
        ])->assertCreated()->json('data.permission.id');

        $role = $this->withToken($token)->postJson('/api/v1/platform/roles', [
            'name' => 'Reviewer',
            'slug' => 'reviewer',
            'permission_ids' => [$permission],
        ])->assertCreated()->json('data.role.id');

        $this->withToken($token)->getJson('/api/v1/platform/roles')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'reviewer']);
        $this->withToken($token)->getJson('/api/v1/platform/permissions')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'custom.reviews.manage']);

        $this->assertDatabaseHas('system_settings', ['key' => 'maintenance_mode', 'value' => 'true']);
        $this->assertDatabaseHas('role_permissions', ['role_id' => $role, 'permission_id' => $permission]);
    }

    public function test_platform_owner_can_moderate_products_and_audit_reason_while_preserving_the_product_record(): void
    {
        [$shop, , $shopToken] = $this->makeShopOwner();
        [$platformOwner, $platformToken] = $this->makePlatformOwner();
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'name' => 'Prohibited item',
            'sku' => 'PROHIBITED-01',
        ]);

        $this->withToken($platformToken)->getJson('/api/v1/platform/products?status=active')
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.shop_name', $shop->name)
            ->assertJsonPath('data.0.name', 'Prohibited item');

        $this->withToken($platformToken)->deleteJson("/api/v1/platform/products/{$product->id}", [
            'reason' => 'This item violates platform policy.',
        ])->assertOk()
            ->assertJsonPath('data.product.id', $product->id);

        $this->assertSoftDeleted('products', ['id' => $product->id]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $platformOwner->id,
            'shop_id' => $shop->id,
            'action' => 'product.moderated_removed',
            'module' => 'products',
            'entity_id' => $product->id,
        ]);
        $audit = AuditLog::query()->where('action', 'product.moderated_removed')->firstOrFail();
        $this->assertSame('This item violates platform policy.', $audit->new_values['reason']);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'name' => 'Prohibited item']);
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($shopToken)->getJson('/api/v1/platform/products')->assertForbidden();
    }

    public function test_product_moderation_requires_the_dedicated_platform_permission_and_removal_reason(): void
    {
        [, $token] = $this->makePlatformOwner();
        $permission = Permission::query()->where('slug', 'platform.products.moderate')->firstOrFail();
        Role::query()->where('slug', 'platform-owner')->firstOrFail()->permissions()->detach($permission->id);

        $this->withToken($token)->getJson('/api/v1/platform/products')->assertForbidden();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        Role::query()->where('slug', 'platform-owner')->firstOrFail()->permissions()->attach($permission->id);

        $product = Product::factory()->create();
        $this->withToken($token)->deleteJson("/api/v1/platform/products/{$product->id}", [
            'reason' => 'no',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this->withToken($token)->deleteJson("/api/v1/platform/products/{$product->id}", [
            'reason' => '     ',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this->assertDatabaseHas('products', ['id' => $product->id, 'deleted_at' => null]);
    }

    /** @return array{User, string} */
    private function makePlatformOwner(): array
    {
        $user = User::factory()->create();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => Role::query()->where('slug', 'platform-owner')->value('id'),
            'shop_id' => null,
        ]);

        return [$user, $user->createToken('platform-owner')->plainTextToken];
    }

    /** @return array{Shop, User, string} */
    private function makeShopOwner(): array
    {
        $owner = User::factory()->create();
        $shop = Shop::factory()->create(['owner_id' => $owner->id]);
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
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'shop-'.$shop->id.'.myanmarbiz.com',
            'type' => 'subdomain',
        ]);

        return [$shop, $owner, $owner->createToken('shop-owner')->plainTextToken];
    }
}
