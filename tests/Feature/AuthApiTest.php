<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    public function test_customer_can_register_and_receives_a_sanctum_token(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Aye Chan',
            'email' => ' AYE@example.com ',
            'phone' => '+95 9 1234 56789',
            'password' => 'SecurePassword123',
            'password_confirmation' => 'SecurePassword123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'aye@example.com')
            ->assertJsonPath('data.user.phone', '+959123456789')
            ->assertJsonPath('data.user.status', 'active')
            ->assertJsonStructure(['data' => ['user' => ['id', 'name', 'email', 'phone'], 'token']])
            ->assertJsonMissingPath('data.user.password');

        $user = User::where('email', 'aye@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('SecurePassword123', $user->password));
        $this->assertTrue($user->hasRole('customer'));
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_user_can_login_with_email_or_phone_and_login_is_tracked(): void
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'phone' => '+959123456789',
            'password' => 'SecurePassword123',
            'last_login_at' => null,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'login' => 'USER@example.com',
            'password' => 'SecurePassword123',
        ])->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonStructure(['data' => ['user', 'token']]);

        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'auth.login',
            'module' => 'auth',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'login' => '+95 (9) 1234-56789',
            'password' => 'SecurePassword123',
        ])->assertOk()
            ->assertJsonPath('data.user.id', $user->id);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_invalid_credentials_and_inactive_accounts_are_rejected(): void
    {
        $user = User::factory()->create(['password' => 'SecurePassword123']);

        $this->postJson('/api/v1/auth/login', [
            'login' => $user->email,
            'password' => 'incorrect',
        ])->assertUnauthorized()
            ->assertJsonPath('success', false);

        $user->update(['status' => 'suspended']);
        $this->postJson('/api/v1/auth/login', [
            'login' => $user->email,
            'password' => 'SecurePassword123',
        ])->assertUnauthorized();
    }

    public function test_logout_revokes_the_current_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'auth.logout',
            'module' => 'auth',
        ]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_refresh_rotates_the_current_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-device', ['api'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/auth/refresh')
            ->assertOk()
            ->assertJsonStructure(['data' => ['user', 'token']]);

        $newToken = $response->json('data.token');
        $this->assertNotSame($token, $newToken);
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($newToken)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_authenticated_user_can_read_me_and_update_profile(): void
    {
        $user = User::factory()->create([
            'email' => 'old@example.com',
            'phone' => '+959111111111',
        ]);
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonMissingPath('data.user.password');

        $this->withToken($token)->putJson('/api/v1/auth/profile', [
            'name' => 'Updated Name',
            'email' => 'new@example.com',
            'phone' => '+95 9 2222 22222',
        ])->assertOk()
            ->assertJsonPath('data.user.name', 'Updated Name')
            ->assertJsonPath('data.user.email', 'new@example.com')
            ->assertJsonPath('data.user.phone', '+959222222222');

        $user->refresh();
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->phone_verified_at);
    }

    public function test_profile_update_requires_a_field_and_validates_unique_email(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/auth/profile', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('profile');

        $this->withToken($token)->putJson('/api/v1/auth/profile', [
            'email' => $otherUser->email,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_password_change_keeps_current_token_and_revokes_other_tokens(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword123']);
        $currentToken = $user->createToken('current', ['api'])->plainTextToken;
        $otherToken = $user->createToken('other', ['api'])->plainTextToken;

        $this->withToken($currentToken)->putJson('/api/v1/auth/password', [
            'current_password' => 'OldPassword123',
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewPassword123', $user->fresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->withToken($currentToken)->getJson('/api/v1/auth/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }
}
