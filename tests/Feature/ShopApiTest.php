<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\ShopMember;
use App\Models\StoredFile;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Tenant\TenantContext;
use App\Services\Tenant\TenantQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ShopApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    public function test_platform_owner_can_create_list_update_suspend_and_delete_shops(): void
    {
        $platformOwner = User::factory()->create();
        $platformRole = Role::where('slug', 'platform-owner')->firstOrFail();
        UserRole::create(['user_id' => $platformOwner->id, 'role_id' => $platformRole->id]);
        $owner = User::factory()->create();
        $token = $platformOwner->createToken('platform', ['api'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/platform/shops', [
            'name' => 'Yangon Store',
            'owner_id' => $owner->id,
            'city' => 'Yangon',
        ])->assertCreated()
            ->assertJsonPath('data.shop.status', 'pending')
            ->assertJsonMissingPath('data.shop.owner_id');

        $shopId = $response->json('data.shop.id');
        $this->assertDatabaseHas('shop_members', [
            'shop_id' => $shopId,
            'user_id' => $owner->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('user_roles', [
            'shop_id' => $shopId,
            'user_id' => $owner->id,
            'role_id' => Role::where('slug', 'shop-owner')->value('id'),
        ]);

        $this->withToken($token)->getJson('/api/v1/platform/shops?status=pending')
            ->assertOk()
            ->assertJsonPath('data.0.id', $shopId)
            ->assertJsonPath('meta.total', 1);
        $this->withToken($token)->putJson("/api/v1/platform/shops/{$shopId}", [
            'status' => 'active',
        ])->assertOk()
            ->assertJsonPath('data.shop.status', 'active');
        $this->withToken($token)->putJson("/api/v1/platform/shops/{$shopId}", [
            'status' => 'suspended',
        ])->assertOk()
            ->assertJsonPath('data.shop.status', 'suspended');
        $this->withToken($token)->deleteJson("/api/v1/platform/shops/{$shopId}")
            ->assertOk();
        $this->assertSoftDeleted('shops', ['id' => $shopId]);
    }

    public function test_platform_shop_routes_are_denied_to_non_platform_users(): void
    {
        $user = User::factory()->create();
        $shop = Shop::factory()->create();
        $token = $user->createToken('ordinary', ['api'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/platform/shops')->assertForbidden();
        $this->withToken($token)->getJson("/api/v1/platform/shops/{$shop->id}")->assertForbidden();
    }

    public function test_shop_owner_can_read_update_and_manage_only_resolved_shop(): void
    {
        $owner = User::factory()->create();
        $shop = $this->makeOwnedShop($owner, ['name' => 'Before']);
        $otherShop = Shop::factory()->active()->create();
        $token = $owner->createToken('owner', ['api'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/shop')
            ->assertOk()
            ->assertJsonPath('data.shop.id', $shop->id)
            ->assertJsonPath('data.shop.name', 'Before');
        $this->withToken($token)->putJson('/api/v1/shop', [
            'name' => 'After',
            'currency' => 'usd',
        ])->assertOk()
            ->assertJsonPath('data.shop.name', 'After')
            ->assertJsonPath('data.shop.currency', 'USD');
        $this->assertSame('After', $shop->fresh()->name);

        $domain = ShopDomain::factory()->active()->create(['shop_id' => $otherShop->id]);
        $this->withToken($token)
            ->getJson("http://{$domain->domain}/api/v1/shop")
            ->assertForbidden();
    }

    public function test_shop_staff_can_read_only_their_current_shop_access_context(): void
    {
        $owner = User::factory()->create();
        $shop = $this->makeOwnedShop($owner);
        $staffUser = User::factory()->create();
        $shop->members()->create([
            'user_id' => $staffUser->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::query()->create([
            'user_id' => $staffUser->id,
            'role_id' => Role::query()->where('slug', 'staff')->value('id'),
            'shop_id' => $shop->id,
        ]);
        $token = $staffUser->createToken('staff', ['api'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/shop')
            ->assertOk()
            ->assertJsonPath('data.shop.id', $shop->id)
            ->assertJsonPath('data.roles.0', 'staff')
            ->assertJsonFragment(['shop.dashboard.view'])
            ->assertJsonFragment(['shop.products.view']);

        $this->withToken($token)->putJson('/api/v1/shop', ['name' => 'Unauthorized update'])
            ->assertForbidden();
    }

    public function test_shop_owner_cannot_set_status_or_update_an_unowned_shop(): void
    {
        $owner = User::factory()->create();
        $shop = $this->makeOwnedShop($owner);
        $token = $owner->createToken('owner', ['api'])->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/shop', ['status' => 'active'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertSame('pending', $shop->fresh()->status->value);
    }

    public function test_shop_settings_are_tenant_scoped_and_typed(): void
    {
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();
        $shopA = $this->makeOwnedShop($ownerA);
        $shopB = $this->makeOwnedShop($ownerB);
        $token = $ownerA->createToken('owner-a', ['api'])->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/shop/settings', [
            'settings' => [
                ['key' => 'checkout.enabled', 'type' => 'boolean', 'value' => true],
                ['key' => 'tax.rate', 'type' => 'decimal', 'value' => '0.075'],
                ['key' => 'checkout.rules', 'type' => 'json', 'value' => ['cod' => true]],
            ],
        ])->assertOk()
            ->assertJsonPath('data.settings.0.key', 'checkout.enabled');

        $shopB->settings()->create(['key' => 'private.setting', 'value' => 'B only', 'type' => 'string']);
        $response = $this->withToken($token)->getJson('/api/v1/shop/settings')->assertOk();
        $this->assertSame(3, count($response->json('data.settings')));
        $this->assertDatabaseHas('shop_settings', [
            'shop_id' => $shopA->id,
            'key' => 'tax.rate',
            'value' => '0.075',
            'type' => 'decimal',
        ]);
        $this->assertDatabaseHas('shop_settings', [
            'shop_id' => $shopB->id,
            'key' => 'private.setting',
        ]);
    }

    public function test_checkout_payment_settings_validate_supported_methods_and_deposit_percentages(): void
    {
        $owner = User::factory()->create();
        $shop = $this->makeOwnedShop($owner);
        $token = $owner->createToken('payment-settings', ['api'])->plainTextToken;
        $options = [
            [
                'code' => 'cash_on_delivery',
                'label' => 'Cash on delivery',
                'requires_proof' => false,
            ],
            [
                'code' => 'bank_transfer',
                'label' => 'Bank transfer',
                'requires_proof' => true,
                'instructions' => 'Transfer to the shop account.',
            ],
            [
                'code' => 'deposit_cod',
                'label' => '25% deposit',
                'requires_proof' => true,
                'instructions' => 'Transfer the deposit to the shop account.',
                'deposit_percentage' => '25',
            ],
        ];

        $this->withToken($token)->putJson('/api/v1/shop/settings', [
            'settings' => [[
                'key' => 'checkout.payment_options',
                'type' => 'json',
                'value' => $options,
            ]],
        ])->assertOk();
        $this->assertDatabaseHas('shop_settings', [
            'shop_id' => $shop->id,
            'key' => 'checkout.payment_options',
        ]);

        $options[2]['deposit_percentage'] = '100.01';
        $this->withToken($token)->putJson('/api/v1/shop/settings', [
            'settings' => [[
                'key' => 'checkout.payment_options',
                'type' => 'json',
                'value' => $options,
            ]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['settings.0.value.2.deposit_percentage']);
    }

    public function test_authorized_shop_staff_can_manage_their_current_shop_settings_and_logo_only(): void
    {
        $owner = User::factory()->create();
        $shop = $this->makeOwnedShop($owner);
        $otherShop = $this->makeOwnedShop(User::factory()->create());
        $staff = User::factory()->create();
        $shop->members()->create([
            'user_id' => $staff->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $staffRole = Role::query()->where('slug', 'staff')->firstOrFail();
        $staffRole->permissions()->syncWithoutDetaching(
            Permission::query()->whereIn('slug', ['shop.dashboard.view', 'shop.settings.update'])
                ->pluck('id'),
        );
        UserRole::query()->create([
            'user_id' => $staff->id,
            'role_id' => $staffRole->id,
            'shop_id' => $shop->id,
        ]);
        $token = $staff->createToken('settings-staff', ['api'])->plainTextToken;
        $ownLogo = $this->makePublicShopLogo($shop, $staff);
        $otherLogo = $this->makePublicShopLogo($otherShop, $owner);

        $this->withToken($token)->getJson('/api/v1/shop/settings')->assertOk();
        $this->withToken($token)->putJson('/api/v1/shop', [
            'name' => 'Updated by Staff',
            'logo_file_id' => $ownLogo->id,
        ])->assertOk()
            ->assertJsonPath('data.shop.name', 'Updated by Staff')
            ->assertJsonPath('data.shop.logo.id', $ownLogo->id)
            ->assertJsonPath('data.shop.logo.visibility', 'public');

        $this->assertSame('Updated by Staff', $shop->fresh()->name);
        $this->withToken($token)->putJson('/api/v1/shop', [
            'logo_file_id' => $otherLogo->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('logo_file_id');

        $this->assertSame($ownLogo->id, $shop->fresh()->logo_file_id);
        $this->withToken($token)->putJson('/api/v1/shop/settings', [
            'settings' => [
                ['key' => 'checkout.enabled', 'type' => 'boolean', 'value' => true],
            ],
        ])->assertOk();

        $domain = ShopDomain::factory()->active()->create(['shop_id' => $otherShop->id]);
        $this->withToken($token)->getJson("http://{$domain->domain}/api/v1/shop/settings")
            ->assertForbidden();
    }

    public function test_tenant_resolution_rejects_ambiguous_membership_without_a_matching_domain(): void
    {
        $owner = User::factory()->create();
        $shopA = $this->makeOwnedShop($owner);
        $this->makeOwnedShop($owner);
        $token = $owner->createToken('owner', ['api'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/shop')->assertStatus(409);

        $context = app(TenantContext::class);
        $context->setCurrentShop($shopA);
        $members = app(TenantQuery::class)->forCurrentTenant(ShopMember::query())->get();
        $this->assertSame([$shopA->id], $members->pluck('shop_id')->all());
    }

    public function test_matching_shop_domain_resolves_the_selected_tenant_for_multi_shop_owner(): void
    {
        $owner = User::factory()->create();
        $this->makeOwnedShop($owner, ['name' => 'First Shop']);
        $selectedShop = $this->makeOwnedShop($owner, ['name' => 'Second Shop']);
        $domain = ShopDomain::factory()->active()->create(['shop_id' => $selectedShop->id]);
        $token = $owner->createToken('owner', ['api'])->plainTextToken;

        $this->withToken($token)->getJson("http://{$domain->domain}/api/v1/shop")
            ->assertOk()
            ->assertJsonPath('data.shop.id', $selectedShop->id)
            ->assertJsonPath('data.shop.name', 'Second Shop');
    }

    public function test_suspended_and_inactive_shops_are_not_available_to_tenants(): void
    {
        $owner = User::factory()->create();
        $shop = $this->makeOwnedShop($owner, ['status' => 'suspended']);
        $token = $owner->createToken('owner', ['api'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/shop')->assertForbidden();

        $shop->update(['status' => 'inactive']);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/shop')->assertForbidden();
    }

    private function makeOwnedShop(User $owner, array $attributes = []): Shop
    {
        $shop = Shop::factory()->create([
            'owner_id' => $owner->id,
            ...$attributes,
        ]);
        $shop->members()->create([
            'user_id' => $owner->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $role = Role::where('slug', 'shop-owner')->firstOrFail();
        UserRole::create([
            'user_id' => $owner->id,
            'role_id' => $role->id,
            'shop_id' => $shop->id,
        ]);

        return $shop;
    }

    private function makePublicShopLogo(Shop $shop, User $uploader): StoredFile
    {
        return StoredFile::query()->create([
            'uuid' => (string) Str::uuid(),
            'shop_id' => $shop->id,
            'uploaded_by' => $uploader->id,
            'disk' => 'public',
            'path' => "shops/{$shop->id}/shop_logo/logo.png",
            'original_name' => 'logo.png',
            'filename' => 'logo.png',
            'mime_type' => 'image/png',
            'extension' => 'png',
            'size' => 100,
            'visibility' => 'public',
            'category' => 'shop_logo',
        ]);
    }
}
