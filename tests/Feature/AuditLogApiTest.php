<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Audit\AuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AuditLogApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        $this->seed();
    }

    public function test_shop_audit_logs_are_authorized_and_tenant_scoped(): void
    {
        [$shop, $host, $owner] = $this->makeShopOwner('audit-one');
        [$otherShop] = $this->makeShopOwner('audit-two');
        $audit = app(AuditService::class);
        $audit->record('product.created', 'products', shop: $shop, actor: $owner, newValues: ['name' => 'A']);
        $audit->record('product.created', 'products', shop: $otherShop, newValues: ['name' => 'B']);
        $token = $owner->createToken('audit')->plainTextToken;

        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/audit-logs")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.action', 'product.created')
            ->assertJsonPath('data.0.new_values.name', 'A');

        $unauthorized = User::factory()->create();
        $this->app['auth']->forgetGuards();
        $this->withToken($unauthorized->createToken('no-audit')->plainTextToken)
            ->getJson("http://{$host}/api/v1/shop/audit-logs")
            ->assertForbidden();
    }

    public function test_platform_owner_can_view_audit_logs_and_regular_users_cannot(): void
    {
        $user = User::factory()->create();
        app(AuditService::class)->record('auth.login', 'auth', $user, $user);
        $platformOwner = User::factory()->create();
        UserRole::query()->create([
            'user_id' => $platformOwner->id,
            'role_id' => Role::query()->where('slug', 'platform-owner')->value('id'),
            'shop_id' => null,
        ]);

        $this->withToken($platformOwner->createToken('platform')->plainTextToken)
            ->getJson('/api/v1/platform/audit-logs')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.action', 'auth.login');

        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken('customer')->plainTextToken)
            ->getJson('/api/v1/platform/audit-logs')
            ->assertForbidden();
    }

    public function test_audit_entries_cannot_be_updated_or_deleted(): void
    {
        $log = AuditLog::query()->create([
            'action' => 'auth.login',
            'module' => 'auth',
        ]);

        try {
            $log->update(['action' => 'tampered']);
            $this->fail('Audit updates should be rejected.');
        } catch (LogicException $exception) {
            $this->assertSame('Audit logs are immutable.', $exception->getMessage());
        }

        try {
            $log->delete();
            $this->fail('Audit deletes should be rejected.');
        } catch (LogicException $exception) {
            $this->assertSame('Audit logs are immutable.', $exception->getMessage());
        }
    }

    /** @return array{Shop, string, User} */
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

        return [$shop, $host, $owner];
    }
}
