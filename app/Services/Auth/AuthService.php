<?php

namespace App\Services\Auth;

use App\Enums\UserStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Audit\AuditService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * @return array{user: User, token: string}
     */
    public function registerCustomer(array $attributes): array
    {
        return DB::transaction(function () use ($attributes): array {
            $user = User::create([
                'name' => $attributes['name'],
                'email' => $attributes['email'],
                'phone' => $attributes['phone'] ?? null,
                'password' => $attributes['password'],
                'status' => UserStatus::Active,
            ]);

            $customerRole = Role::query()->where('slug', 'customer')->firstOrFail();
            UserRole::query()->create([
                'user_id' => $user->id,
                'role_id' => $customerRole->id,
                'shop_id' => null,
            ]);

            return [
                'user' => $user,
                'token' => $user->createToken('web', ['api'])->plainTextToken,
            ];
        });
    }

    /**
     * @return array{user: User, token: string}
     *
     * @throws AuthenticationException
     */
    public function login(string $login, string $password, string $deviceName = 'web'): array
    {
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';
        $user = User::query()->where($field, $login)->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            throw new AuthenticationException('Invalid credentials.');
        }

        if ($user->status !== UserStatus::Active) {
            throw new AuthenticationException('Invalid credentials.');
        }

        return DB::transaction(function () use ($user, $deviceName): array {
            $user->forceFill(['last_login_at' => now()])->save();
            $token = $user->createToken($deviceName, ['api'])->plainTextToken;
            $this->audit->record('auth.login', 'auth', $user, $user, newValues: ['device_name' => $deviceName]);

            return ['user' => $user, 'token' => $token];
        });
    }

    public function revokeCurrentToken(User $user): void
    {
        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            throw new AuthorizationException('A personal access token is required.');
        }

        DB::transaction(function () use ($user, $token): void {
            $this->audit->record('auth.logout', 'auth', $user, $user);
            $token->delete();
        });
    }

    /**
     * Rotate the presented personal access token; the old token is revoked.
     *
     * @return array{user: User, token: string}
     */
    public function refreshToken(User $user): array
    {
        $currentToken = $user->currentAccessToken();
        if (! $currentToken instanceof PersonalAccessToken) {
            throw new AuthorizationException('A personal access token is required.');
        }

        return DB::transaction(function () use ($user, $currentToken): array {
            $lockedToken = PersonalAccessToken::query()
                ->whereKey($currentToken->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedToken) {
                throw new AuthenticationException('Token is no longer valid.');
            }

            $name = $lockedToken->name;
            $abilities = $lockedToken->abilities ?? [];
            $lockedToken->delete();

            return [
                'user' => $user,
                'token' => $user->createToken($name, $abilities)->plainTextToken,
            ];
        });
    }

    public function updateProfile(User $user, array $attributes): User
    {
        return DB::transaction(function () use ($user, $attributes): User {
            if (isset($attributes['email']) && $attributes['email'] !== $user->email) {
                $attributes['email_verified_at'] = null;
            }

            if (array_key_exists('phone', $attributes) && $attributes['phone'] !== $user->phone) {
                $attributes['phone_verified_at'] = null;
            }

            $user->fill($attributes)->save();

            return $user->refresh();
        });
    }

    public function changePassword(User $user, string $password): void
    {
        DB::transaction(function () use ($user, $password): void {
            $currentToken = $user->currentAccessToken();
            $user->forceFill(['password' => $password])->save();

            $tokens = $user->tokens();
            if ($currentToken instanceof PersonalAccessToken) {
                $tokens->whereKeyNot($currentToken->getKey());
            }
            $tokens->delete();
        });
    }
}
