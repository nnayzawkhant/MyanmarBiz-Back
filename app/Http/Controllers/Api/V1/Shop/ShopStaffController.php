<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Enums\ShopMemberStatus;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Models\ShopStaffInvitation;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\ShopStaffInvitationNotification;
use App\Notifications\ShopStaffPasswordResetNotification;
use App\Services\Audit\AuditService;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShopStaffController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $shop = $this->currentShop();
        Gate::authorize('shopStaff.view', $shop);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['invited', 'active', 'suspended'])],
            'role' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $members = $this->staffQuery($shop)
            ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                $query->whereHas('user', fn (Builder $users) => $users->where(
                    fn (Builder $matches) => $matches
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%"),
                ));
            })
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['role'] ?? null, function (Builder $query, string $role) use ($shop): void {
                $query->whereHas('user.roleAssignments', fn (Builder $assignments) => $assignments
                    ->where('shop_id', $shop->getKey())
                    ->whereHas('role', fn (Builder $roles) => $roles->where('slug', $role)));
            })
            ->with(['user.roleAssignments.role.permissions'])
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::paginated(
            'Shop staff retrieved successfully.',
            $members,
            fn (ShopMember $member): array => $this->staffData($member, $shop),
        );
    }

    public function roles(): JsonResponse
    {
        $shop = $this->currentShop();
        Gate::authorize('shopStaff.view', $shop);
        $roles = $this->assignableRoles($shop, request()->user())
            ->with('permissions:id,name,slug,module')->orderBy('name')->get();

        return ApiResponse::success('Shop staff roles retrieved successfully.', [
            'roles' => $roles->map(static fn (Role $role): array => [
                'id' => $role->getKey(),
                'name' => $role->name,
                'slug' => $role->slug,
                'description' => $role->description,
                'permissions' => $role->permissions->map(static fn (Permission $permission): array => [
                    'slug' => $permission->slug,
                    'module' => $permission->module,
                ])->values(),
            ])->values(),
        ]);
    }

    public function show(int $user): JsonResponse
    {
        $shop = $this->currentShop();
        Gate::authorize('shopStaff.view', $shop);
        $member = $this->staffQuery($shop)
            ->with(['user.roleAssignments.role.permissions'])
            ->where('user_id', $user)
            ->firstOrFail();

        return ApiResponse::success('Shop staff member retrieved successfully.', [
            'staff' => $this->staffData($member, $shop),
        ]);
    }

    public function invite(Request $request): JsonResponse
    {
        $shop = $this->currentShop();
        Gate::authorize('shopStaff.manage', $shop);
        $request->merge([
            'email' => is_string($request->input('email')) ? mb_strtolower(trim($request->input('email'))) : $request->input('email'),
        ]);
        $attributes = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9]{6,20}$/'],
            'role_id' => ['required', 'integer', 'exists:roles,id'],
        ]);
        $role = $this->assignableRoles($shop, $request->user())->whereKey($attributes['role_id'])->first();
        if (! $role) {
            throw ValidationException::withMessages(['role_id' => ['Select an assignable shop staff role.']]);
        }

        [$user, $plainToken, $member] = DB::transaction(function () use ($attributes, $shop, $role): array {
            $user = User::query()->where('email', $attributes['email'])->lockForUpdate()->first();
            if ($user && ($user->hasRole('platform-owner') || $user->hasRole('customer'))) {
                throw ValidationException::withMessages([
                    'email' => ['This account cannot be added as shop staff.'],
                ]);
            }
            if ($user && ((int) $shop->owner_id === (int) $user->getKey() || $user->hasRole('shop-owner', $shop))) {
                throw ValidationException::withMessages([
                    'email' => ['The shop owner cannot be invited as staff.'],
                ]);
            }

            if (! $user) {
                $user = User::query()->create([
                    'name' => $attributes['name'],
                    'email' => $attributes['email'],
                    'phone' => $attributes['phone'] ?? null,
                    'password' => Str::random(64),
                    'status' => UserStatus::Pending,
                ]);
            } elseif (! in_array($user->status, [UserStatus::Active, UserStatus::Pending], true)) {
                throw ValidationException::withMessages([
                    'email' => ['This account is not eligible for a staff invitation.'],
                ]);
            }

            $member = ShopMember::query()->where('shop_id', $shop->getKey())
                ->where('user_id', $user->getKey())->lockForUpdate()->first();
            if ($member && $member->status !== ShopMemberStatus::Removed) {
                throw ValidationException::withMessages([
                    'email' => ['This account is already a member of the shop.'],
                ]);
            }
            $member = ShopMember::query()->updateOrCreate(
                ['shop_id' => $shop->getKey(), 'user_id' => $user->getKey()],
                ['status' => ShopMemberStatus::Invited, 'joined_at' => null],
            );
            UserRole::query()->where('user_id', $user->getKey())
                ->where('shop_id', $shop->getKey())->delete();
            UserRole::query()->create([
                'user_id' => $user->getKey(),
                'role_id' => $role->getKey(),
                'shop_id' => $shop->getKey(),
            ]);

            ShopStaffInvitation::query()->where('shop_id', $shop->getKey())
                ->where('user_id', $user->getKey())->whereNull('accepted_at')->delete();
            $plainToken = Str::random(64);
            $invitation = ShopStaffInvitation::query()->create([
                'shop_id' => $shop->getKey(),
                'user_id' => $user->getKey(),
                'created_by' => request()->user()->getKey(),
                'email' => $user->email,
                'token_hash' => hash('sha256', $plainToken),
                'expires_at' => now()->addHours(48),
            ]);
            $this->audit->record('staff.invited', 'staff', $member, request()->user(), shop: $shop, newValues: [
                'staff_user_id' => $user->getKey(),
                'role' => $role->slug,
                'email' => $user->email,
            ]);

            return [$user, $plainToken, $member];
        });

        $user->notify(new ShopStaffInvitationNotification($shop, $plainToken));
        $member->load(['user.roleAssignments.role.permissions']);

        return ApiResponse::success('Staff invitation sent successfully.', [
            'staff' => $this->staffData($member, $shop),
        ], status: 201);
    }

    public function update(Request $request, int $user): JsonResponse
    {
        $shop = $this->currentShop();
        Gate::authorize('shopStaff.manage', $shop);
        $member = $this->staffQuery($shop)->where('user_id', $user)->firstOrFail();
        abort_if((int) $member->user_id === (int) $request->user()->getKey(), 422, 'You cannot change your own staff access.');
        $attributes = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'regex:/^\+?[0-9]{6,20}$/'],
            'role_id' => ['sometimes', 'required', 'integer', 'exists:roles,id'],
        ]);
        if ($attributes === []) {
            throw ValidationException::withMessages(['staff' => ['At least one staff field must be provided.']]);
        }
        $role = isset($attributes['role_id'])
            ? $this->assignableRoles($shop, $request->user())->whereKey($attributes['role_id'])->first()
            : null;
        if (isset($attributes['role_id']) && ! $role) {
            throw ValidationException::withMessages(['role_id' => ['Select an assignable shop staff role.']]);
        }
        if (array_intersect(['name', 'phone'], array_keys($attributes))
            && $member->user->memberships()->where('shop_id', '!=', $shop->getKey())
                ->whereIn('status', ['active', 'invited', 'suspended'])->exists()) {
            throw ValidationException::withMessages([
                'name' => ['Profile details cannot be changed here because this account belongs to another shop.'],
                'phone' => ['Profile details cannot be changed here because this account belongs to another shop.'],
            ]);
        }

        DB::transaction(function () use ($attributes, $member, $role, $shop): void {
            if (array_intersect(['name', 'phone'], array_keys($attributes))) {
                $oldProfile = $member->user->only(['name', 'phone']);
                $member->user->fill(array_intersect_key($attributes, array_flip(['name', 'phone'])))->save();
                $this->audit->record(
                    'staff.profile_updated',
                    'staff',
                    $member,
                    request()->user(),
                    shop: $shop,
                    oldValues: $oldProfile,
                    newValues: $member->user->only(['name', 'phone']),
                );
            }
            if ($role) {
                UserRole::query()->where('user_id', $member->user_id)
                    ->where('shop_id', $shop->getKey())->delete();
                UserRole::query()->create([
                    'user_id' => $member->user_id,
                    'role_id' => $role->getKey(),
                    'shop_id' => $shop->getKey(),
                ]);
                $this->audit->record('staff.role_changed', 'staff', $member, request()->user(), shop: $shop, newValues: [
                    'staff_user_id' => $member->user_id,
                    'role' => $role->slug,
                ]);
            }
        });

        $member->refresh()->load(['user.roleAssignments.role.permissions']);

        return ApiResponse::success('Shop staff updated successfully.', [
            'staff' => $this->staffData($member, $shop),
        ]);
    }

    public function updateStatus(Request $request, int $user): JsonResponse
    {
        $shop = $this->currentShop();
        Gate::authorize('shopStaff.manage', $shop);
        $member = $this->staffQuery($shop)->where('user_id', $user)->firstOrFail();
        abort_if((int) $member->user_id === (int) $request->user()->getKey(), 422, 'You cannot deactivate your own account.');
        $attributes = $request->validate(['status' => ['required', Rule::in(['active', 'suspended'])]]);
        if ($member->status === ShopMemberStatus::Invited && $attributes['status'] === 'active') {
            throw ValidationException::withMessages([
                'status' => ['Invited staff must accept their invitation before they can be activated.'],
            ]);
        }
        $oldStatus = $member->status->value;
        $member->forceFill([
            'status' => $attributes['status'],
            'joined_at' => $attributes['status'] === 'active' ? ($member->joined_at ?? now()) : $member->joined_at,
        ])->save();
        $this->audit->record('staff.status_changed', 'staff', $member, $request->user(), shop: $shop, oldValues: [
            'status' => $oldStatus,
        ], newValues: [
            'status' => $member->status->value,
        ]);
        $member->load(['user.roleAssignments.role.permissions']);

        return ApiResponse::success('Shop staff status updated successfully.', [
            'staff' => $this->staffData($member, $shop),
        ]);
    }

    public function sendPasswordReset(Request $request, int $user): JsonResponse
    {
        $shop = $this->currentShop();
        Gate::authorize('shopStaff.manage', $shop);
        $member = $this->staffQuery($shop)->where('user_id', $user)->firstOrFail();
        abort_if((int) $member->user_id === (int) $request->user()->getKey(), 422, 'Use your own account password settings.');
        $token = Password::broker()->createToken($member->user);
        $member->user->notify(new ShopStaffPasswordResetNotification($shop, $token));

        return ApiResponse::success('Password reset email sent successfully.');
    }

    public function resendInvitation(Request $request, int $user): JsonResponse
    {
        $shop = $this->currentShop();
        Gate::authorize('shopStaff.manage', $shop);
        $member = $this->staffQuery($shop)->where('user_id', $user)->firstOrFail();
        abort_unless($member->status === ShopMemberStatus::Invited, 409, 'Only invited staff can receive another invitation.');

        [$invitationToken] = DB::transaction(function () use ($member, $shop, $request): array {
            ShopStaffInvitation::query()->where('shop_id', $shop->getKey())
                ->where('user_id', $member->user_id)
                ->whereNull('accepted_at')
                ->delete();
            $token = Str::random(64);
            ShopStaffInvitation::query()->create([
                'shop_id' => $shop->getKey(),
                'user_id' => $member->user_id,
                'created_by' => $request->user()->getKey(),
                'email' => $member->user->email,
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours(48),
            ]);
            $this->audit->record('staff.invitation_resent', 'staff', $member, $request->user(), shop: $shop, newValues: [
                'staff_user_id' => $member->user_id,
            ]);

            return [$token];
        });
        $member->user->notify(new ShopStaffInvitationNotification($shop, $invitationToken));

        return ApiResponse::success('Staff invitation sent successfully.');
    }

    public function cancelInvitation(Request $request, int $user): JsonResponse
    {
        $shop = $this->currentShop();
        Gate::authorize('shopStaff.manage', $shop);
        $member = $this->staffQuery($shop)->where('user_id', $user)->firstOrFail();
        abort_unless($member->status === ShopMemberStatus::Invited, 409, 'Only pending invitations can be cancelled.');

        DB::transaction(function () use ($member, $shop, $request): void {
            ShopStaffInvitation::query()->where('shop_id', $shop->getKey())
                ->where('user_id', $member->user_id)->whereNull('accepted_at')->delete();
            UserRole::query()->where('user_id', $member->user_id)
                ->where('shop_id', $shop->getKey())->delete();
            $member->forceFill(['status' => ShopMemberStatus::Removed])->save();
            $this->audit->record('staff.invitation_cancelled', 'staff', $member, $request->user(), shop: $shop, newValues: [
                'staff_user_id' => $member->user_id,
            ]);
        });

        return ApiResponse::success('Staff invitation cancelled successfully.');
    }

    public function acceptInvitation(Request $request): JsonResponse
    {
        $attributes = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'token' => ['required', 'string', 'max:128'],
            'password' => ['nullable', 'string', 'confirmed', 'min:12'],
        ]);
        $email = mb_strtolower(trim($attributes['email']));
        $invitation = ShopStaffInvitation::query()
            ->where('email', $email)
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->where('token_hash', hash('sha256', $attributes['token']))
            ->with(['user', 'shop'])
            ->firstOrFail();

        DB::transaction(function () use ($attributes, $invitation): void {
            $locked = ShopStaffInvitation::query()->lockForUpdate()->findOrFail($invitation->getKey());
            abort_if($locked->accepted_at || $locked->expires_at->isPast(), 422, 'This invitation is no longer valid.');
            $user = User::query()->lockForUpdate()->findOrFail($locked->user_id);
            $member = ShopMember::query()->where('shop_id', $locked->shop_id)
                ->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail();
            if ($user->status === UserStatus::Pending) {
                $password = $attributes['password'] ?? null;
                if (! is_string($password) || strlen($password) < 12
                    || ! preg_match('/[a-z]/', $password)
                    || ! preg_match('/[A-Z]/', $password)
                    || ! preg_match('/[0-9]/', $password)) {
                    throw ValidationException::withMessages([
                        'password' => ['Set a password with at least 12 characters, including upper- and lowercase letters and a number.'],
                    ]);
                }
                $user->forceFill(['password' => $password, 'status' => UserStatus::Active])->save();
            } elseif ($user->status !== UserStatus::Active) {
                throw ValidationException::withMessages(['email' => ['This account cannot accept the invitation.']]);
            } elseif (isset($attributes['password']) && $attributes['password'] !== '') {
                throw ValidationException::withMessages([
                    'password' => ['Existing accounts keep their current password when accepting a shop invitation.'],
                ]);
            }

            $member->forceFill(['status' => ShopMemberStatus::Active, 'joined_at' => now()])->save();
            $locked->forceFill(['accepted_at' => now()])->save();
            $this->audit->record('staff.invitation_accepted', 'staff', $member, $user, $locked->shop, newValues: [
                'staff_user_id' => $user->getKey(),
            ]);
        });

        return ApiResponse::success('Shop staff invitation accepted successfully.', [
            'shop' => ['name' => $invitation->shop->name],
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $attributes = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'min:12', 'regex:/[a-z]/', 'regex:/[A-Z]/', 'regex:/[0-9]/'],
        ]);
        $status = Password::reset($attributes, function (User $user, string $password): void {
            $user->forceFill(['password' => $password])->save();
            $user->tokens()->delete();
        });
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => [__($status)]]);
        }

        return ApiResponse::success('Password reset successfully.');
    }

    private function currentShop(): Shop
    {
        return $this->tenantContext->currentShop();
    }

    private function staffQuery(Shop $shop): Builder
    {
        return ShopMember::query()
            ->where('shop_id', $shop->getKey())
            ->where('user_id', '!=', $shop->owner_id)
            ->whereIn('status', ['invited', 'active', 'suspended'])
            ->whereHas('user.roleAssignments', fn (Builder $assignments) => $assignments
                ->where('shop_id', $shop->getKey())
                ->whereHas('role', fn (Builder $roles) => $roles->whereNotIn('slug', ['platform-owner', 'shop-owner', 'customer'])));
    }

    private function assignableRoles(Shop $shop, User $actor): Builder
    {
        return Role::query()
            ->whereNotIn('slug', ['platform-owner', 'shop-owner', 'customer'])
            ->when(
                (int) $shop->owner_id !== (int) $actor->getKey(),
                fn (Builder $roles) => $roles->where('slug', '!=', 'shop-manager'),
            )
            ->whereHas('permissions', fn (Builder $permissions) => $permissions
                ->where('slug', 'not like', 'platform.%'))
            ->whereDoesntHave('permissions', fn (Builder $permissions) => $permissions
                ->where(function (Builder $query): void {
                    $query->where('slug', 'like', 'platform.%')
                        ->orWhere('slug', 'like', 'customer.%')
                        ->orWhere('slug', 'like', 'storefront.%');
                }));
    }

    /**
     * @return array<string, mixed>
     */
    private function staffData(ShopMember $member, Shop $shop): array
    {
        $assignments = $member->user->roleAssignments
            ->where('shop_id', $shop->getKey())
            ->filter(fn (UserRole $assignment) => $assignment->role !== null);
        $permissions = $assignments->flatMap(fn (UserRole $assignment) => $assignment->role->permissions->pluck('slug'))
            ->unique()->values();

        return [
            'id' => $member->user->getKey(),
            'name' => $member->user->name,
            'email' => $member->user->email,
            'phone' => $member->user->phone,
            'status' => $member->status->value,
            'roles' => $assignments->map(static fn (UserRole $assignment): array => [
                'id' => $assignment->role->getKey(),
                'name' => $assignment->role->name,
                'slug' => $assignment->role->slug,
            ])->values(),
            'permissions' => $permissions,
            'last_login_at' => $member->user->last_login_at?->toISOString(),
            'created_at' => $member->created_at?->toISOString(),
        ];
    }
}
