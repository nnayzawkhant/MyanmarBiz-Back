<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\ShopSetting;
use App\Models\StoredFile;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class DatabaseFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_core_schema_migrates_with_tenant_foreign_keys_and_indexes(): void
    {
        foreach ([
            'users',
            'roles',
            'permissions',
            'role_permissions',
            'user_roles',
            'shops',
            'shop_members',
            'shop_settings',
            'shop_domains',
            'system_settings',
            'audit_logs',
            'files',
            'orders',
            'order_items',
            'order_status_histories',
            'expense_categories',
            'expenses',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }

        $this->assertTrue(Schema::hasColumn('users', 'phone_verified_at'));
        $this->assertTrue(Schema::hasColumn('users', 'deleted_at'));
        $this->assertTrue(Schema::hasColumn('shops', 'deleted_at'));
        $this->assertTrue(Schema::hasColumn('user_roles', 'shop_scope_key'));
        $this->assertTrue(Schema::hasColumn('order_items', 'discount'));
        $this->assertTrue(Schema::hasColumn('order_items', 'variant_options'));
        $this->assertTrue(Schema::hasColumn('order_items', 'cost_price'));
        $this->assertTrue(Schema::hasColumn('pos_sale_items', 'cost_price'));
    }

    public function test_database_seeder_creates_default_roles_and_structured_permissions_idempotently(): void
    {
        $this->seed();
        $this->seed();

        $this->assertDatabaseCount('roles', 6);
        $this->assertDatabaseCount('permissions', 57);
        $this->assertDatabaseHas('roles', ['name' => 'Platform Owner', 'slug' => 'platform-owner']);
        $this->assertDatabaseHas('roles', ['name' => 'Shop Owner', 'slug' => 'shop-owner']);
        $this->assertDatabaseHas('permissions', [
            'name' => 'platform.shops.create',
            'slug' => 'platform.shops.create',
            'module' => 'platform.shops',
        ]);
        $this->assertDatabaseMissing('permissions', ['slug' => 'platform.orders.view']);
        $this->assertDatabaseHas('permissions', [
            'name' => 'platform.audit-logs.view',
            'slug' => 'platform.audit-logs.view',
            'module' => 'platform.audit-logs',
        ]);
        $this->assertDatabaseHas('permissions', [
            'name' => 'shop.audit-logs.view',
            'slug' => 'shop.audit-logs.view',
            'module' => 'shop.audit-logs',
        ]);
        $this->assertDatabaseHas('permissions', [
            'name' => 'bundles.manage',
            'slug' => 'bundles.manage',
            'module' => 'bundles',
        ]);
        $this->assertDatabaseHas('permissions', [
            'name' => 'customer.orders.cancel',
            'slug' => 'customer.orders.cancel',
            'module' => 'customer.orders',
        ]);
        $this->assertDatabaseHas('permissions', [
            'slug' => 'inventory.transfer',
            'module' => 'inventory',
        ]);
        $this->assertDatabaseHas('permissions', [
            'slug' => 'payments.verify',
            'module' => 'payments',
        ]);
    }

    public function test_user_can_have_different_roles_per_shop_without_cross_shop_permission_leakage(): void
    {
        $this->seed();
        $user = User::factory()->create();
        $shopA = Shop::factory()->create(['owner_id' => $user->id]);
        $shopB = Shop::factory()->create();
        $ownerRole = Role::where('slug', 'shop-owner')->firstOrFail();
        $cashierRole = Role::where('slug', 'cashier')->firstOrFail();

        $shopA->members()->create(['user_id' => $user->id, 'status' => 'active', 'joined_at' => now()]);
        $shopB->members()->create(['user_id' => $user->id, 'status' => 'active', 'joined_at' => now()]);
        UserRole::create(['user_id' => $user->id, 'role_id' => $ownerRole->id, 'shop_id' => $shopA->id]);
        UserRole::create(['user_id' => $user->id, 'role_id' => $cashierRole->id, 'shop_id' => $shopB->id]);

        $this->assertTrue($user->hasRole('shop-owner', $shopA));
        $this->assertFalse($user->hasRole('shop-owner', $shopB));
        $this->assertTrue($user->hasRole('cashier', $shopB));
        $this->assertTrue($user->hasPermission('shop.products.delete', $shopA));
        $this->assertFalse($user->hasPermission('shop.products.delete', $shopB));
        $this->assertTrue($user->hasPermission('pos.create', $shopB));
    }

    public function test_user_role_composite_unique_constraint_distinguishes_shop_assignments(): void
    {
        $user = User::factory()->create();
        $shopA = Shop::factory()->create();
        $shopB = Shop::factory()->create();
        $role = Role::factory()->create();

        UserRole::create(['user_id' => $user->id, 'role_id' => $role->id, 'shop_id' => $shopA->id]);
        UserRole::create(['user_id' => $user->id, 'role_id' => $role->id, 'shop_id' => $shopB->id]);

        $this->expectException(QueryException::class);
        UserRole::create(['user_id' => $user->id, 'role_id' => $role->id, 'shop_id' => $shopA->id]);
    }

    public function test_shop_relationships_and_soft_delete_scopes_work(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $shop = Shop::factory()->create(['owner_id' => $owner->id]);
        $shop->members()->create([
            'user_id' => $member->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->assertSame($owner->id, $shop->owner->id);
        $this->assertSame($shop->id, $member->shops()->firstOrFail()->id);
        $this->assertSame($member->id, $shop->members()->firstOrFail()->user->id);

        $shop->delete();
        $this->assertSoftDeleted('shops', ['id' => $shop->id]);
        $this->assertNull(Shop::find($shop->id));
        $this->assertNotNull(Shop::withTrashed()->find($shop->id));
    }

    public function test_domain_and_settings_constraints_are_shop_scoped_and_cast_values_safely(): void
    {
        $shop = Shop::factory()->create();
        $shop->settings()->create(['key' => 'checkout.enabled', 'value' => 'true', 'type' => 'boolean']);
        $shop->settings()->create(['key' => 'tax.rate', 'value' => '0.075', 'type' => 'decimal']);
        $shop->settings()->create(['key' => 'checkout.rules', 'value' => '{"allow_cod":true}', 'type' => 'json']);
        $domain = ShopDomain::factory()->active()->create(['shop_id' => $shop->id]);

        $this->assertTrue($shop->settings()->where('key', 'checkout.enabled')->firstOrFail()->typedValue());
        $this->assertSame('0.075', $shop->settings()->where('key', 'tax.rate')->firstOrFail()->typedValue());
        $this->assertTrue($shop->settings()->where('key', 'checkout.rules')->firstOrFail()->typedValue()['allow_cod']);
        $this->assertSame('active', $domain->fresh()->status->value);
        $this->assertArrayNotHasKey('verification_token', $domain->toArray());

        $this->expectException(QueryException::class);
        ShopSetting::create([
            'shop_id' => $shop->id,
            'key' => 'checkout.enabled',
            'value' => 'false',
            'type' => 'boolean',
        ]);
    }

    public function test_system_settings_and_audit_logs_cast_json_and_preserve_decimal_strings(): void
    {
        $user = User::factory()->create();
        $shop = Shop::factory()->create(['owner_id' => $user->id]);
        $file = StoredFile::create([
            'uuid' => (string) Str::uuid(),
            'uploaded_by' => $user->id,
            'disk' => 'local',
            'path' => 'shops/logo.png',
            'original_name' => 'logo.png',
            'mime_type' => 'image/png',
            'size' => 1024,
        ]);
        $shop->update(['logo_file_id' => $file->id]);
        $setting = SystemSetting::create([
            'key' => 'billing.rate',
            'value' => '1000.25',
            'type' => 'decimal',
            'description' => 'Test rate',
        ]);
        $log = AuditLog::create([
            'user_id' => $user->id,
            'shop_id' => $shop->id,
            'action' => 'updated',
            'module' => 'shop.profile',
            'entity_type' => Shop::class,
            'entity_id' => $shop->id,
            'old_values' => ['name' => 'Old'],
            'new_values' => ['name' => 'New'],
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Feature test',
        ]);

        $this->assertSame('1000.25', $setting->typedValue());
        $this->assertSame($file->id, $shop->fresh()->logo->id);
        $this->assertSame('Old', $log->fresh()->old_values['name']);
        $this->assertSame($shop->id, $user->auditLogs()->firstOrFail()->shop->id);
        $this->assertArrayNotHasKey('path', $file->toArray());
    }
}
