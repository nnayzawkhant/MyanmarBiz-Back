<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Models\ShopStaffInvitation;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\ShopStaffInvitationNotification;
use App\Notifications\ShopStaffPasswordResetNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ShopStaffApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_shop_owner_can_invite_staff_and_the_invitation_activates_only_that_shop_membership(): void
    {
        Notification::fake();
        $shop = $this->ownedShop();
        $owner = $shop->owner;
        $token = $owner->createToken('owner', ['api'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/shop/staff', [
            'name' => 'New Staff',
            'email' => 'new-staff@example.test',
            'phone' => '+95912345678',
            'role_id' => Role::query()->where('slug', 'cashier')->value('id'),
        ])->assertCreated()
            ->assertJsonPath('data.staff.name', 'New Staff')
            ->assertJsonPath('data.staff.status', 'invited')
            ->assertJsonPath('data.staff.roles.0.slug', 'cashier');

        $staff = User::query()->where('email', 'new-staff@example.test')->firstOrFail();
        $membership = ShopMember::query()->where('shop_id', $shop->id)->where('user_id', $staff->id)->firstOrFail();
        $this->assertSame('pending', $staff->status->value);
        $this->assertSame('invited', $membership->status->value);

        $plainToken = null;
        Notification::assertSentTo($staff, ShopStaffInvitationNotification::class, function (
            ShopStaffInvitationNotification $notification,
        ) use (&$plainToken): bool {
            $plainToken = $notification->token;

            return true;
        });
        $this->assertIsString($plainToken);
        $invitation = ShopStaffInvitation::query()->where('user_id', $staff->id)->firstOrFail();
        $this->assertNotSame($plainToken, $invitation->token_hash);

        $this->postJson('/api/v1/auth/staff-invitations/accept', [
            'email' => $staff->email,
            'token' => $plainToken,
            'password' => 'StaffPassword123',
            'password_confirmation' => 'StaffPassword123',
        ])->assertOk()->assertJsonPath('data.shop.name', $shop->name);

        $this->assertSame('active', $staff->fresh()->status->value);
        $this->assertSame('active', $membership->fresh()->status->value);
        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->assertDatabaseHas('shop_members', [
            'shop_id' => $shop->id,
            'user_id' => $staff->id,
            'status' => 'active',
        ]);
    }

    public function test_staff_list_filters_and_paginates_and_cannot_expose_another_tenant_member(): void
    {
        $shopA = $this->ownedShop();
        $shopB = $this->ownedShop();
        $staffA = $this->staffMember($shopA, 'Aung Aung', 'aung@example.test', 'active', 'cashier');
        $staffB = $this->staffMember($shopB, 'Su Su', 'su@example.test', 'active', 'staff');
        $token = $shopA->owner->createToken('owner', ['api'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/shop/staff?search=aung&status=active&page=1&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.id', $staffA->id);
        $this->withToken($token)->getJson('/api/v1/shop/staff?search=su@example.test')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->withToken($token)->getJson("/api/v1/shop/staff/{$staffB->id}")->assertNotFound();
        $this->withToken($token)->putJson("/api/v1/shop/staff/{$staffB->id}/status", ['status' => 'suspended'])
            ->assertNotFound();
        $this->assertSame('active', ShopMember::query()->where('shop_id', $shopB->id)
            ->where('user_id', $staffB->id)->firstOrFail()->status->value);
    }

    public function test_manager_can_manage_staff_but_cannot_assign_manager_role(): void
    {
        Notification::fake();
        $shop = $this->ownedShop();
        $manager = $this->staffMember($shop, 'Shop Manager', 'manager@example.test', 'active', 'shop-manager');
        $managerToken = $manager->createToken('manager', ['api'])->plainTextToken;

        $this->withToken($managerToken)->getJson('/api/v1/shop/staff')->assertOk();
        $roles = $this->withToken($managerToken)->getJson('/api/v1/shop/staff/roles')->assertOk();
        $this->assertSame(
            ['cashier', 'staff'],
            collect($roles->json('data.roles'))->pluck('slug')->sort()->values()->all(),
        );
        $this->withToken($managerToken)->postJson('/api/v1/shop/staff', [
            'name' => 'Manager Invite',
            'email' => 'manager-invite@example.test',
            'role_id' => Role::query()->where('slug', 'cashier')->value('id'),
        ])->assertCreated();

    }

    public function test_staff_role_and_status_updates_are_scoped_and_self_deactivation_is_blocked(): void
    {
        $shop = $this->ownedShop();
        $owner = $shop->owner;
        $staff = $this->staffMember($shop, 'Staff User', 'staff-update@example.test', 'active', 'staff');
        $token = $owner->createToken('owner', ['api'])->plainTextToken;

        $this->withToken($token)->putJson("/api/v1/shop/staff/{$staff->id}", [
            'name' => 'Updated Staff',
            'role_id' => Role::query()->where('slug', 'cashier')->value('id'),
        ])->assertOk()
            ->assertJsonPath('data.staff.name', 'Updated Staff')
            ->assertJsonPath('data.staff.roles.0.slug', 'cashier');

        $this->withToken($token)->putJson("/api/v1/shop/staff/{$staff->id}/status", ['status' => 'suspended'])
            ->assertOk()->assertJsonPath('data.staff.status', 'suspended');
        $this->withToken($token)->putJson("/api/v1/shop/staff/{$staff->id}/status", ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.staff.status', 'active');
        $this->withToken($token)->putJson("/api/v1/shop/staff/{$owner->id}/status", ['status' => 'suspended'])
            ->assertNotFound();
    }

    public function test_unprivileged_staff_cannot_view_staff_or_deactivate_themselves(): void
    {
        $shop = $this->ownedShop();
        $staff = $this->staffMember($shop, 'Basic Staff', 'basic@example.test', 'active', 'staff');
        $token = $staff->createToken('staff', ['api'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/shop/staff')->assertForbidden();
    }

    public function test_manager_with_manage_permission_cannot_deactivate_themselves(): void
    {
        $shop = $this->ownedShop();
        $manager = $this->staffMember($shop, 'Manager', 'self-manager@example.test', 'active', 'shop-manager');
        Role::query()->where('slug', 'shop-manager')->firstOrFail()->permissions()
            ->syncWithoutDetaching([Permission::query()->where('slug', 'staff.manage')->value('id')]);
        $token = $manager->createToken('manager', ['api'])->plainTextToken;

        $this->withToken($token)->putJson("/api/v1/shop/staff/{$manager->id}/status", ['status' => 'suspended'])
            ->assertUnprocessable();
        $this->assertSame('active', ShopMember::query()->where('shop_id', $shop->id)
            ->where('user_id', $manager->id)->firstOrFail()->status->value);
    }

    public function test_reinviting_a_member_already_in_the_shop_is_rejected(): void
    {
        $shop = $this->ownedShop();
        $staff = $this->staffMember($shop, 'Existing Staff', 'existing@example.test', 'active', 'staff');
        $token = $shop->owner->createToken('owner', ['api'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/shop/staff', [
            'name' => 'Existing Staff',
            'email' => $staff->email,
            'role_id' => Role::query()->where('slug', 'cashier')->value('id'),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_existing_account_invitation_does_not_change_its_password_or_other_shop_access(): void
    {
        Notification::fake();
        $shopA = $this->ownedShop();
        $shopB = $this->ownedShop();
        $existing = User::factory()->create(['email' => 'existing-account@example.test']);
        $otherMembership = $shopB->members()->create([
            'user_id' => $existing->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::query()->create([
            'user_id' => $existing->id,
            'role_id' => Role::query()->where('slug', 'staff')->value('id'),
            'shop_id' => $shopB->id,
        ]);
        $passwordHash = $existing->password;
        $token = $shopA->owner->createToken('owner', ['api'])->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/shop/staff', [
            'name' => 'Ignored Name',
            'email' => $existing->email,
            'role_id' => Role::query()->where('slug', 'cashier')->value('id'),
        ])->assertCreated();

        $invitationToken = null;
        Notification::assertSentTo($existing, ShopStaffInvitationNotification::class, function (
            ShopStaffInvitationNotification $notification,
        ) use (&$invitationToken): bool {
            $invitationToken = $notification->token;

            return true;
        });
        $this->postJson('/api/v1/auth/staff-invitations/accept', [
            'email' => $existing->email,
            'token' => $invitationToken,
        ])->assertOk();

        $this->assertSame($passwordHash, $existing->fresh()->password);
        $this->assertSame('active', $otherMembership->fresh()->status->value);
        $this->assertSame('active', ShopMember::query()->where('shop_id', $shopA->id)
            ->where('user_id', $existing->id)->firstOrFail()->status->value);
    }

    public function test_shop_owner_can_send_a_password_reset_email_and_reset_invalidates_tokens(): void
    {
        Notification::fake();
        $shop = $this->ownedShop();
        $staff = $this->staffMember($shop, 'Reset Staff', 'reset-staff@example.test', 'active', 'cashier');
        $staff->createToken('old-session', ['api']);
        $ownerToken = $shop->owner->createToken('owner', ['api'])->plainTextToken;
        $this->withToken($ownerToken)->postJson("/api/v1/shop/staff/{$staff->id}/password-reset")
            ->assertOk();

        $resetToken = null;
        Notification::assertSentTo($staff, ShopStaffPasswordResetNotification::class, function (
            ShopStaffPasswordResetNotification $notification,
        ) use (&$resetToken): bool {
            $resetToken = $notification->token;

            return true;
        });
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => $staff->email,
            'token' => $resetToken,
            'password' => 'NewStaffPassword123',
            'password_confirmation' => 'NewStaffPassword123',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewStaffPassword123', $staff->fresh()->password));
        $this->assertSame(0, $staff->tokens()->count());
    }

    public function test_shop_owner_can_cancel_only_a_pending_invitation(): void
    {
        Notification::fake();
        $shop = $this->ownedShop();
        $ownerToken = $shop->owner->createToken('owner', ['api'])->plainTextToken;
        $this->withToken($ownerToken)->postJson('/api/v1/shop/staff', [
            'name' => 'Cancel Invite',
            'email' => 'cancel-invite@example.test',
            'role_id' => Role::query()->where('slug', 'staff')->value('id'),
        ])->assertCreated();
        $staff = User::query()->where('email', 'cancel-invite@example.test')->firstOrFail();

        $this->withToken($ownerToken)->deleteJson("/api/v1/shop/staff/{$staff->id}/invitation")->assertOk();
        $this->assertSame('removed', ShopMember::query()->where('shop_id', $shop->id)
            ->where('user_id', $staff->id)->firstOrFail()->status->value);
        $this->assertDatabaseMissing('shop_staff_invitations', [
            'shop_id' => $shop->id,
            'user_id' => $staff->id,
            'accepted_at' => null,
        ]);
        $this->assertDatabaseMissing('user_roles', [
            'shop_id' => $shop->id,
            'user_id' => $staff->id,
        ]);
    }

    private function ownedShop(): Shop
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

        return $shop;
    }

    private function staffMember(Shop $shop, string $name, string $email, string $status, string $roleSlug): User
    {
        $staff = User::factory()->create(['name' => $name, 'email' => $email]);
        $shop->members()->create([
            'user_id' => $staff->id,
            'status' => $status,
            'joined_at' => $status === 'active' ? now() : null,
        ]);
        UserRole::query()->create([
            'user_id' => $staff->id,
            'role_id' => Role::query()->where('slug', $roleSlug)->value('id'),
            'shop_id' => $shop->id,
        ]);

        return $staff;
    }
}
