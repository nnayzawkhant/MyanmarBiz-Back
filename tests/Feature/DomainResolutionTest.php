<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Domain\DomainProofChecker;
use App\Services\Domain\DomainResolver;
use App\Services\Domain\ShopDomainService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DomainResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        config(['tenancy.allow_platform_single_shop' => true]);
        $this->seed();
    }

    public function test_subdomain_resolves_the_shop_from_the_request_host(): void
    {
        $shop = Shop::factory()->active()->create();
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'fashion.myanmarbiz.com',
            'type' => 'subdomain',
            'is_primary' => true,
        ]);

        $this->getJson('http://fashion.myanmarbiz.com/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.tenant.type', 'shop')
            ->assertJsonPath('data.tenant.host', 'fashion.myanmarbiz.com')
            ->assertJsonPath('data.shop.id', $shop->id)
            ->assertJsonPath('data.domain.id', $domain->id)
            ->assertJsonMissingPath('data.domain.verification_token');
    }

    public function test_platform_owner_can_provision_a_subdomain_for_a_shop(): void
    {
        $shop = Shop::factory()->active()->create();
        $platformOwner = User::factory()->create();
        $platformRole = Role::where('slug', 'platform-owner')->firstOrFail();
        UserRole::create(['user_id' => $platformOwner->id, 'role_id' => $platformRole->id]);
        $token = $platformOwner->createToken('platform', ['api'])->plainTextToken;

        $this->withToken($token)->postJson("/api/v1/platform/shops/{$shop->id}/domains/subdomain", [
            'label' => 'beauty',
            'is_primary' => true,
        ])->assertCreated()
            ->assertJsonPath('data.domain.domain', 'beauty.myanmarbiz.com')
            ->assertJsonPath('data.domain.status', 'active')
            ->assertJsonPath('data.domain.is_primary', true);

        $this->getJson('http://beauty.myanmarbiz.com/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.shop.id', $shop->id);
    }

    public function test_platform_domain_list_includes_complete_shop_resource(): void
    {
        $shop = Shop::factory()->active()->create();
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'listed.myanmarbiz.com',
            'type' => 'subdomain',
        ]);
        $platformOwner = User::factory()->create();
        $platformRole = Role::where('slug', 'platform-owner')->firstOrFail();
        UserRole::create(['user_id' => $platformOwner->id, 'role_id' => $platformRole->id]);
        $token = $platformOwner->createToken('platform', ['api'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/platform/domains?page=1&per_page=100&sort=-created_at')
            ->assertOk()
            ->assertJsonPath('data.0.id', $domain->id)
            ->assertJsonPath('data.0.shop.id', $shop->id)
            ->assertJsonPath('data.0.shop.status', 'active')
            ->assertJsonPath('data.0.shop.currency', 'MMK');
    }

    public function test_custom_domain_resolves_to_its_owning_shop(): void
    {
        $shop = Shop::factory()->active()->create(['email' => 'private@fashionhouse.com']);
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'www.fashionhouse.com',
            'type' => 'custom',
        ]);

        $this->getJson('http://www.fashionhouse.com/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.shop.id', $shop->id)
            ->assertJsonMissingPath('data.shop.email')
            ->assertJsonPath('data.domain.domain', 'www.fashionhouse.com')
            ->assertJsonPath('data.tenant.domain_id', $domain->id);
    }

    public function test_unknown_platform_admin_and_local_hosts_are_classified_safely(): void
    {
        $this->getJson('http://unknown.example/api/v1/domain/resolve')->assertNotFound();

        $this->getJson('http://myanmarbiz.com/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.tenant.type', 'platform')
            ->assertJsonPath('data.shop', null);

        $this->getJson('http://admin.myanmarbiz.com/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.tenant.type', 'admin');

        $this->getJson('http://localhost/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.tenant.type', 'development');
    }

    public function test_local_host_resolves_the_only_active_shop_when_enabled(): void
    {
        config(['tenancy.allow_public_localhost_single_shop' => true]);
        $shop = Shop::factory()->active()->create();

        $this->getJson('http://localhost/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.tenant.type', 'shop')
            ->assertJsonPath('data.tenant.host', 'localhost')
            ->assertJsonPath('data.shop.id', $shop->id)
            ->assertJsonPath('data.domain', null);
    }

    public function test_local_host_refuses_ambiguous_shop_selection(): void
    {
        config(['tenancy.allow_public_localhost_single_shop' => true]);
        Shop::factory()->active()->count(2)->create();

        $this->getJson('http://localhost/api/v1/domain/resolve')
            ->assertStatus(409);
    }

    public function test_configured_localhost_shop_domain_resolves_even_when_multiple_shops_exist(): void
    {
        config(['tenancy.allow_public_localhost_single_shop' => true]);
        Shop::factory()->active()->create();
        $targetShop = Shop::factory()->active()->create();
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $targetShop->id,
            'domain' => 'target-shop.localhost',
            'type' => 'subdomain',
        ]);

        $this->getJson('http://target-shop.localhost/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.tenant.type', 'shop')
            ->assertJsonPath('data.tenant.host', 'target-shop.localhost')
            ->assertJsonPath('data.shop.id', $targetShop->id)
            ->assertJsonPath('data.domain.id', $domain->id);
    }

    public function test_local_host_does_not_select_a_shop_when_single_shop_fallback_is_disabled(): void
    {
        config(['tenancy.allow_public_localhost_single_shop' => false]);
        Shop::factory()->active()->create();

        $this->getJson('http://localhost/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.tenant.type', 'development')
            ->assertJsonPath('data.shop', null);
    }

    public function test_host_normalization_is_case_and_trailing_dot_insensitive(): void
    {
        $resolver = app(DomainResolver::class);

        $this->assertSame('fashion.myanmarbiz.com', $resolver->normalizeHost('FASHION.MYANMARBIZ.COM.'));
        $this->assertSame('::1', $resolver->normalizeHost('[::1]'));
    }

    public function test_non_active_domain_statuses_do_not_resolve(): void
    {
        $shop = Shop::factory()->active()->create();
        ShopDomain::factory()->create([
            'shop_id' => $shop->id,
            'domain' => 'inactive.example',
            'type' => 'custom',
            'status' => 'suspended',
        ]);

        $this->getJson('http://inactive.example/api/v1/domain/resolve')->assertNotFound();
    }

    public function test_custom_domain_submission_dns_verification_and_platform_approval_flow(): void
    {
        $owner = User::factory()->create();
        $shop = $this->makeOwnedShop($owner);
        $token = $owner->createToken('owner', ['api'])->plainTextToken;
        $response = $this->withToken($token)->postJson('/api/v1/shop/domains', [
            'domain' => 'WWW.FashionHouse.com.',
        ])->assertCreated()
            ->assertJsonPath('data.domain.domain', 'www.fashionhouse.com')
            ->assertJsonPath('data.domain.status', 'pending')
            ->assertJsonMissingPath('data.domain.verification_token');

        $domainId = $response->json('data.domain.id');
        $verification = $response->json('data.verification');
        $this->assertSame('_myanmarbiz-verification.www.fashionhouse.com', $verification['record_name']);
        $domain = ShopDomain::findOrFail($domainId);
        $this->assertNotSame($verification['record_value'], $domain->verification_token);

        $this->app->bind(DomainProofChecker::class, fn () => new class implements DomainProofChecker
        {
            public function hasVerificationRecord(string $domain, string $token): bool
            {
                return $domain === 'www.fashionhouse.com' && $token === request()->header('X-Proof-Token');
            }
        });

        $this->withToken($token)->postJson("/api/v1/shop/domains/{$domainId}/verify", [
            'token' => $this->verificationToken($verification['record_value']),
        ])->assertAccepted()
            ->assertJsonPath('data.domain.status', 'verification_required');

        $plainToken = $this->verificationToken($verification['record_value']);
        $this->withToken($token)->withHeader('X-Proof-Token', $plainToken)
            ->postJson("/api/v1/shop/domains/{$domainId}/verify", ['token' => $plainToken])
            ->assertOk()
            ->assertJsonPath('data.domain.status', 'verified');

        $platformOwner = User::factory()->create();
        $platformRole = Role::where('slug', 'platform-owner')->firstOrFail();
        UserRole::create(['user_id' => $platformOwner->id, 'role_id' => $platformRole->id]);
        $platformToken = $platformOwner->createToken('platform', ['api'])->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($platformToken)->postJson("/api/v1/platform/domains/{$domainId}/approve", [
            'is_primary' => true,
        ])->assertOk()
            ->assertJsonPath('data.domain.status', 'active')
            ->assertJsonPath('data.domain.is_primary', true);
        $this->assertSame('www.fashionhouse.com', $domain->fresh()->domain);
        $this->getJson('http://www.fashionhouse.com/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.shop.id', $shop->id);
    }

    public function test_shop_owner_cannot_claim_reserved_or_invalid_domains(): void
    {
        $owner = User::factory()->create();
        $this->makeOwnedShop($owner);
        $token = $owner->createToken('owner', ['api'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/shop/domains', [
            'domain' => 'admin.myanmarbiz.com',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('domain');

        $this->withToken($token)->postJson('/api/v1/shop/domains', [
            'domain' => 'https://evil.example/path',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('domain');
    }

    public function test_domains_are_unique_and_primary_domain_is_exclusive_per_shop(): void
    {
        $shopA = Shop::factory()->active()->create();
        $shopB = Shop::factory()->active()->create();
        $first = ShopDomain::factory()->active()->create([
            'shop_id' => $shopA->id,
            'domain' => 'one.example',
            'is_primary' => true,
        ]);
        $second = ShopDomain::factory()->active()->create([
            'shop_id' => $shopA->id,
            'domain' => 'two.example',
            'is_primary' => false,
        ]);

        $this->assertDatabaseCount('shop_domains', 2);
        $this->assertTrue($first->is_primary);
        $this->assertFalse($second->is_primary);

        $this->expectException(QueryException::class);
        ShopDomain::factory()->create(['shop_id' => $shopB->id, 'domain' => 'one.example']);
    }

    public function test_approving_a_new_primary_domain_clears_the_previous_primary(): void
    {
        $owner = User::factory()->create();
        $shop = $this->makeOwnedShop($owner);
        $oldPrimary = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'old.example',
            'is_primary' => true,
        ]);
        $verified = ShopDomain::factory()->create([
            'shop_id' => $shop->id,
            'domain' => 'new.example',
            'status' => 'verified',
            'verified_at' => now(),
        ]);

        app(ShopDomainService::class)->approve($verified, true);

        $this->assertFalse($oldPrimary->fresh()->is_primary);
        $this->assertTrue($verified->fresh()->is_primary);
        $this->assertSame(1, ShopDomain::where('shop_id', $shop->id)->where('is_primary', true)->count());
    }

    public function test_database_rejects_two_primary_domains_for_one_shop(): void
    {
        $shop = Shop::factory()->create();
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'primary-one.example',
            'is_primary' => true,
        ]);

        $this->expectException(QueryException::class);
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'primary-two.example',
            'is_primary' => true,
        ]);
    }

    public function test_host_resolution_cannot_be_used_to_access_another_shops_private_api(): void
    {
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();
        $shopA = $this->makeOwnedShop($ownerA);
        $this->makeOwnedShop($ownerB);
        ShopDomain::factory()->active()->create([
            'shop_id' => $shopA->id,
            'domain' => 'fashion.myanmarbiz.com',
            'type' => 'subdomain',
        ]);
        $token = $ownerB->createToken('owner-b', ['api'])->plainTextToken;

        $this->withToken($token)->getJson('http://fashion.myanmarbiz.com/api/v1/shop')
            ->assertForbidden();

        $this->getJson('http://fashion.myanmarbiz.com/api/v1/domain/resolve')
            ->assertOk()
            ->assertJsonPath('data.shop.id', $shopA->id);
    }

    private function makeOwnedShop(User $owner): Shop
    {
        $shop = Shop::factory()->active()->create(['owner_id' => $owner->id]);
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
        $businessPlan = SubscriptionPlan::query()->where('slug', 'business')->firstOrFail();
        $shop->subscriptions()->create([
            'subscription_plan_id' => $businessPlan->id,
            'status' => 'active',
            'starts_at' => now(),
        ]);

        return $shop;
    }

    private function verificationToken(string $recordValue): string
    {
        return substr($recordValue, strlen('myanmarbiz-verification='));
    }
}
