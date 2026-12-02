<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    public function test_shop_permission_requires_active_membership_and_shop_scoped_role(): void
    {
        $user = User::factory()->create();
        $shop = Shop::factory()->active()->create();
        $cashier = Role::where('slug', 'cashier')->firstOrFail();
        UserRole::create(['user_id' => $user->id, 'role_id' => $cashier->id, 'shop_id' => $shop->id]);

        $this->assertFalse($user->hasPermission('pos.create', $shop));
        $this->assertFalse($user->hasRole('cashier', $shop));

        $shop->members()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->assertTrue($user->hasPermission('pos.create', $shop));
        $this->assertTrue($user->hasRole('cashier', $shop));
        $this->assertFalse($user->hasPermission('pos.refund', $shop));
        $this->assertTrue($user->can('pos.create', $shop));
        $this->assertFalse($user->can('pos.refund', $shop));
    }

    public function test_shop_permissions_do_not_leak_across_tenant_assignments(): void
    {
        $user = User::factory()->create();
        $assignedShop = Shop::factory()->active()->create();
        $otherShop = Shop::factory()->active()->create();
        $cashier = Role::where('slug', 'cashier')->firstOrFail();

        foreach ([$assignedShop, $otherShop] as $shop) {
            $shop->members()->create([
                'user_id' => $user->id,
                'status' => 'active',
                'joined_at' => now(),
            ]);
        }

        UserRole::create([
            'user_id' => $user->id,
            'role_id' => $cashier->id,
            'shop_id' => $assignedShop->id,
        ]);

        $this->assertTrue($user->hasPermission('pos.create', $assignedShop));
        $this->assertFalse($user->hasPermission('pos.create', $otherShop));
    }

    public function test_global_platform_owner_has_platform_access_but_not_implicit_shop_access(): void
    {
        $user = User::factory()->create();
        $shop = Shop::factory()->active()->create();
        $platformOwner = Role::where('slug', 'platform-owner')->firstOrFail();
        UserRole::create(['user_id' => $user->id, 'role_id' => $platformOwner->id]);

        $this->assertTrue($user->hasPermission('platform.shops.view'));
        $this->assertFalse($user->hasPermission('shop.products.view', $shop));
        $this->assertTrue($user->can('view', $shop));
        $this->assertTrue($user->can('update', $shop));
    }

    public function test_shop_owner_can_manage_only_their_assigned_membership_shop(): void
    {
        $user = User::factory()->create();
        $ownedShop = Shop::factory()->active()->create(['owner_id' => $user->id]);
        $otherShop = Shop::factory()->active()->create();
        $ownerRole = Role::where('slug', 'shop-owner')->firstOrFail();

        $ownedShop->members()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $otherShop->members()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::create([
            'user_id' => $user->id,
            'role_id' => $ownerRole->id,
            'shop_id' => $ownedShop->id,
        ]);
        UserRole::create([
            'user_id' => $user->id,
            'role_id' => $ownerRole->id,
            'shop_id' => $otherShop->id,
        ]);

        $this->assertTrue($user->can('update', $ownedShop));
        $this->assertFalse($user->hasPermission('shop.settings.update', $otherShop));
        $this->assertFalse($user->can('update', $otherShop));
    }

    public function test_permission_middleware_uses_bound_shop_and_denies_another_shop(): void
    {
        Route::bind('shop', fn (string $id) => Shop::query()->findOrFail($id));
        Route::middleware(['api', 'auth:sanctum', 'shop.member', 'permission:pos.create'])
            ->get('/api/testing/shops/{shop}/pos', fn (Shop $shop) => response()->json(['shop_id' => $shop->id]));

        $user = User::factory()->create();
        $permittedShop = Shop::factory()->active()->create();
        $otherShop = Shop::factory()->active()->create();
        $cashier = Role::where('slug', 'cashier')->firstOrFail();
        $permittedShop->members()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::create([
            'user_id' => $user->id,
            'role_id' => $cashier->id,
            'shop_id' => $permittedShop->id,
        ]);
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->withToken($token)->getJson("/api/testing/shops/{$permittedShop->id}/pos")
            ->assertOk()
            ->assertJsonPath('shop_id', $permittedShop->id);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("/api/testing/shops/{$otherShop->id}/pos")
            ->assertForbidden();
    }

    public function test_global_customer_role_can_access_seeded_customer_permissions(): void
    {
        $user = User::factory()->create();
        $customer = Role::where('slug', 'customer')->firstOrFail();
        UserRole::create(['user_id' => $user->id, 'role_id' => $customer->id]);

        $this->assertTrue($user->hasPermission('customer.profile.view'));
        $this->assertTrue($user->hasPermission('storefront.products.view'));
        $this->assertFalse($user->hasPermission('inventory.view'));
    }
}
