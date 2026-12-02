<?php

namespace Tests\Feature;

use App\Enums\UserStatus;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PlatformOwnerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class PlatformOwnerSeederTest extends TestCase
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

    public function test_it_skips_account_creation_when_no_credentials_are_configured(): void
    {
        $this->seed(AccessControlSeeder::class);

        app(PlatformOwnerSeeder::class)->run();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_rejects_partial_credentials_without_creating_an_account(): void
    {
        config(['admin.platform_owner.name' => 'Platform Admin']);
        $this->seed(AccessControlSeeder::class);

        try {
            app(PlatformOwnerSeeder::class)->run();
            $this->fail('Expected incomplete Platform Owner credentials to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('must all be configured together', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_creates_a_global_platform_owner_and_is_idempotent(): void
    {
        $this->configureCredentials();
        $this->seed(AccessControlSeeder::class);

        app(PlatformOwnerSeeder::class)->run();
        $user = User::query()->sole();
        $originalPasswordHash = $user->password;

        config([
            'admin.platform_owner.name' => 'Changed Admin Name',
            'admin.platform_owner.password' => 'Changed-Admin-2027',
        ]);
        app(PlatformOwnerSeeder::class)->run();

        $user->refresh();

        $this->assertSame('admin@example.com', $user->email);
        $this->assertSame('Platform Admin', $user->name);
        $this->assertSame(UserStatus::Active, $user->status);
        $this->assertTrue(Hash::check('Initial-Admin-2026', $user->password));
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertSame(1, $user->roleAssignments()->count());
        $this->assertSame('platform-owner', $user->roleAssignments()->firstOrFail()->role->slug);
        $this->assertNull($user->roleAssignments()->firstOrFail()->shop_id);
    }

    public function test_database_seeder_installs_the_baseline_access_control_and_configured_owner(): void
    {
        $this->configureCredentials();

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseHas('roles', ['slug' => 'platform-owner']);
        $this->assertDatabaseHas('permissions', ['slug' => 'platform.subscriptions.manage']);
        $this->assertDatabaseHas('users', ['email' => 'admin@example.com']);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('user_roles', 1);
    }

    public function test_it_does_not_promote_an_existing_shop_role_account(): void
    {
        $this->configureCredentials();
        $this->seed(AccessControlSeeder::class);
        $user = User::factory()->create(['email' => 'admin@example.com']);
        $user->roleAssignments()->create([
            'role_id' => Role::query()->where('slug', 'shop-owner')->value('id'),
            'shop_id' => null,
        ]);

        try {
            app(PlatformOwnerSeeder::class)->run();
            $this->fail('Expected an existing shop-role account to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Refusing to grant Platform Owner access', $exception->getMessage());
        }

        $this->assertSame(1, $user->roleAssignments()->count());
        $this->assertDatabaseMissing('user_roles', [
            'user_id' => $user->getKey(),
            'role_id' => Role::query()->where('slug', 'platform-owner')->value('id'),
        ]);
    }

    private function configureCredentials(): void
    {
        config([
            'admin.platform_owner.name' => 'Platform Admin',
            'admin.platform_owner.email' => 'ADMIN@example.com',
            'admin.platform_owner.password' => 'Initial-Admin-2026',
        ]);
    }
}
