<?php

namespace Database\Seeders;

use App\Enums\UserStatus;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use RuntimeException;

class PlatformOwnerSeeder extends Seeder
{
    public function run(): void
    {
        $attributes = [
            'name' => trim((string) config('admin.platform_owner.name', '')),
            'email' => mb_strtolower(trim((string) config('admin.platform_owner.email', ''))),
            'password' => (string) config('admin.platform_owner.password', ''),
        ];
        $provided = array_filter($attributes, static fn (string $value): bool => $value !== '');

        if ($provided === []) {
            return;
        }

        if (count($provided) !== count($attributes)) {
            throw new InvalidArgumentException(
                'PLATFORM_OWNER_NAME, PLATFORM_OWNER_EMAIL, and PLATFORM_OWNER_PASSWORD must all be configured together.',
            );
        }

        Validator::make($attributes, [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', Password::min(12)->letters()->mixedCase()->numbers()],
        ])->validate();

        DB::transaction(function () use ($attributes): void {
            $role = Role::query()->where('slug', 'platform-owner')->firstOrFail();
            $user = User::withTrashed()
                ->whereRaw('LOWER(email) = ?', [$attributes['email']])
                ->first();

            if ($user?->trashed()) {
                throw new RuntimeException(
                    'The configured Platform Owner email belongs to a deleted account; restore or replace that account explicitly.',
                );
            }

            if ($user) {
                $assignments = $user->roleAssignments()->with('role')->get();
                $hasGlobalPlatformRole = $assignments->contains(
                    static fn ($assignment): bool => $assignment->shop_id === null
                        && $assignment->role->slug === 'platform-owner',
                );

                if ($hasGlobalPlatformRole) {
                    if ($assignments->contains(
                        static fn ($assignment): bool => $assignment->shop_id !== null
                            || $assignment->role->slug !== 'platform-owner',
                    ) || $user->ownedShops()->exists()
                        || $user->memberships()->exists()
                        || $user->customerProfile()->exists()) {
                        throw new RuntimeException(
                            'The configured Platform Owner account also has shop or customer access.',
                        );
                    }

                    if ($user->status !== UserStatus::Active) {
                        throw new RuntimeException(
                            'The configured Platform Owner account is not active; reactivate it through an authorized account recovery process.',
                        );
                    }

                    return;
                }

                if ($user->status !== UserStatus::Active) {
                    throw new RuntimeException(
                        'Refusing to grant Platform Owner access to an inactive account.',
                    );
                }

                if (
                    $user->roleAssignments()->exists()
                    || $user->ownedShops()->exists()
                    || $user->memberships()->exists()
                    || $user->customerProfile()->exists()
                    || $user->uploadedFiles()->exists()
                ) {
                    throw new RuntimeException(
                        'Refusing to grant Platform Owner access to an existing account with other roles or business data.',
                    );
                }
            } else {
                $user = User::query()->create([
                    'name' => $attributes['name'],
                    'email' => $attributes['email'],
                    'password' => $attributes['password'],
                    'status' => UserStatus::Active,
                ]);
            }

            $user->roleAssignments()->create([
                'role_id' => $role->getKey(),
                'shop_id' => null,
            ]);
        });
    }
}
