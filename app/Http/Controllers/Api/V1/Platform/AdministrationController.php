<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Enums\SettingType;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Audit\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;

class AdministrationController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.dashboard.view');
        $monthExpression = match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => "DATE_FORMAT(created_at, '%Y-%m')",
            'sqlite' => "strftime('%Y-%m', created_at)",
            'pgsql' => "to_char(created_at, 'YYYY-MM')",
            default => throw new \RuntimeException('The platform dashboard does not support monthly aggregation for this database driver.'),
        };
        $periods = collect(range(0, 11))
            ->map(fn (int $offset): Carbon => now()->startOfMonth()->subMonths(11 - $offset));
        $firstMonth = $periods->first();
        $lastMonth = $periods->last();
        $shopsByMonth = Shop::query()
            ->whereBetween('created_at', [$firstMonth, $lastMonth->copy()->endOfMonth()])
            ->selectRaw("{$monthExpression} as month, COUNT(*) as amount")
            ->groupBy('month')
            ->pluck('amount', 'month');
        $monthLabels = $periods->map(fn (Carbon $month): string => $month->format('M y'))->all();
        $monthKeys = $periods->map(fn (Carbon $month): string => $month->format('Y-m'))->all();

        return ApiResponse::success('Platform dashboard retrieved successfully.', [
            'shops' => [
                'total' => Shop::query()->count(),
                'active' => Shop::query()->where('status', 'active')->count(),
                'pending' => Shop::query()->where('status', 'pending')->count(),
                'suspended' => Shop::query()->where('status', 'suspended')->count(),
            ],
            'users' => [
                'total' => User::query()->count(),
                'active' => User::query()->where('status', 'active')->count(),
                'pending' => User::query()->where('status', 'pending')->count(),
            ],
            'recent_shops' => Shop::query()
                ->with(['domains' => fn ($query) => $query->where('is_primary', true)->select(['id', 'shop_id', 'domain'])])
                ->orderByDesc('created_at')
                ->limit(4)
                ->get()
                ->map(fn (Shop $shop): array => [
                    'id' => $shop->getKey(),
                    'name' => $shop->name,
                    'domain' => $shop->domains->first()?->domain,
                    'status' => $shop->status->value,
                    'created_at' => $shop->created_at?->toISOString(),
                ])
                ->all(),
            'recent_activities' => AuditLog::query()
                ->with(['user:id,name', 'shop:id,name'])
                ->whereHas('user.roleAssignments.role', fn ($query) => $query->where('slug', 'platform-owner'))
                ->latest('created_at')
                ->limit(6)
                ->get()
                ->map(fn (AuditLog $activity): array => [
                    'id' => $activity->getKey(),
                    'action' => $activity->action,
                    'user_name' => $activity->user?->name,
                    'shop_name' => $activity->shop?->name,
                    'created_at' => $activity->created_at->toISOString(),
                ])
                ->all(),
            'shop_growth' => [
                'labels' => $monthLabels,
                'values' => array_map(fn (string $month): int => (int) ($shopsByMonth[$month] ?? 0), $monthKeys),
            ],
            'subscriptions' => Subscription::query()
                ->select('status', DB::raw('COUNT(*) as count'))
                ->groupBy('status')
                ->pluck('count', 'status'),
            'pending_domains' => DB::table('shop_domains')->whereIn('status', ['pending', 'verified'])->count(),
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.users.view');
        $perPage = $this->perPage($request);
        $users = User::query()
            ->with(['roleAssignments.role:id,name,slug', 'ownedShops:id,name,owner_id'])
            ->when($request->query('search'), function ($query, $search): void {
                $query->where(fn ($users) => $users->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%"));
            })
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('id')
            ->paginate($perPage);

        return ApiResponse::paginated('Platform users retrieved successfully.', $users, fn (User $user): array => [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'status' => $user->status->value,
            'roles' => $user->roleAssignments->map(fn (UserRole $assignment): array => [
                'name' => $assignment->role->name,
                'slug' => $assignment->role->slug,
                'shop_id' => $assignment->shop_id,
            ])->all(),
            'owned_shops' => $user->ownedShops->map(fn (Shop $shop): array => [
                'id' => $shop->getKey(),
                'name' => $shop->name,
            ])->all(),
            'created_at' => $user->created_at?->toISOString(),
        ]);
    }

    public function updateUserStatus(Request $request, User $user): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.users.view');
        $attributes = $request->validate(['status' => ['required', Rule::in(['active', 'pending', 'suspended', 'disabled'])]]);
        $old = ['status' => $user->status->value];
        $user->forceFill(['status' => $attributes['status']])->save();
        $this->audit->record('user.status_updated', 'users', $user, $request->user(), oldValues: $old, newValues: $attributes);

        return ApiResponse::success('User status updated successfully.', [
            'user' => ['id' => $user->getKey(), 'status' => $user->fresh()->status->value],
        ]);
    }

    public function showUser(Request $request, User $user): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.users.view');
        $user->load(['roleAssignments.role:id,name,slug', 'ownedShops:id,name,owner_id']);

        return ApiResponse::success('Platform user retrieved successfully.', [
            'user' => [
                'id' => $user->getKey(),
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'status' => $user->status->value,
                'roles' => $user->roleAssignments->map(static fn (UserRole $assignment): array => [
                    'id' => $assignment->role->getKey(),
                    'name' => $assignment->role->name,
                    'slug' => $assignment->role->slug,
                    'shop_id' => $assignment->shop_id,
                ])->all(),
            ],
        ]);
    }

    public function assignUserRole(Request $request, User $user): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.roles.manage');
        $attributes = $request->validate([
            'role_id' => ['required', 'integer', 'exists:roles,id'],
            'shop_id' => ['nullable', 'integer', 'exists:shops,id'],
        ]);
        $role = Role::query()->findOrFail($attributes['role_id']);
        if ($user->hasRole('platform-owner') && $role->slug !== 'platform-owner') {
            abort(422, 'A Platform Owner cannot be assigned a shop or customer role.');
        }
        $shopId = $attributes['shop_id'] ?? null;
        if ($role->slug === 'platform-owner' && $shopId !== null) {
            abort(422, 'The Platform Owner role must be global.');
        }
        if ($role->slug !== 'platform-owner' && $shopId === null
            && ! in_array($role->slug, ['customer'], true)) {
            abort(422, 'Shop roles require a shop assignment.');
        }

        $assignment = UserRole::query()->firstOrCreate([
            'user_id' => $user->getKey(),
            'role_id' => $role->getKey(),
            'shop_id' => $shopId,
        ]);
        if ($assignment->wasRecentlyCreated) {
            $this->audit->record('permission.changed', 'permissions', $assignment, $request->user(), oldValues: null, newValues: [
                'target_user_id' => $user->getKey(),
                'role_id' => $role->getKey(),
                'role' => $role->slug,
                'shop_id' => $shopId,
            ]);
        }

        return ApiResponse::success('Role assigned successfully.', [
            'assignment' => [
                'id' => $assignment->getKey(),
                'user_id' => $assignment->user_id,
                'role_id' => $assignment->role_id,
                'shop_id' => $assignment->shop_id,
            ],
        ], status: $assignment->wasRecentlyCreated ? 201 : 200);
    }

    public function roles(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.roles.manage');
        $roles = Role::query()->with('permissions:id,name,slug,module')->orderBy('name')->paginate($this->perPage($request));

        return ApiResponse::paginated('Platform roles retrieved successfully.', $roles, static fn (Role $role): array => [
            'id' => $role->getKey(),
            'name' => $role->name,
            'slug' => $role->slug,
            'description' => $role->description,
            'permissions' => $role->permissions->map(static fn (Permission $permission): array => [
                'id' => $permission->getKey(),
                'slug' => $permission->slug,
            ])->all(),
        ]);
    }

    public function storeRole(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.roles.manage');
        $attributes = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:120', 'alpha_dash', 'unique:roles,slug', Rule::notIn(['platform-owner', 'shop-owner', 'customer'])],
            'description' => ['nullable', 'string', 'max:1000'],
            'permission_ids' => ['sometimes', 'array'],
            'permission_ids.*' => ['integer', 'distinct', 'exists:permissions,id'],
        ]);
        $role = DB::transaction(function () use ($attributes, $request): Role {
            $role = Role::query()->create([
                'name' => $attributes['name'],
                'slug' => $attributes['slug'] ?? Str::slug($attributes['name']),
                'description' => $attributes['description'] ?? null,
            ]);
            $this->syncRolePermissions($role, $attributes['permission_ids'] ?? []);
            $this->audit->record('role.created', 'roles', $role, $request->user(), newValues: [
                'name' => $role->name,
                'slug' => $role->slug,
                'permission_ids' => $attributes['permission_ids'] ?? [],
            ]);

            return $role->load('permissions');
        });

        return ApiResponse::success('Role created successfully.', ['role' => $this->roleData($role)], status: 201);
    }

    public function updateRole(Request $request, Role $role): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.roles.manage');
        abort_if($role->slug === 'platform-owner', 403, 'The Platform Owner role cannot be modified.');
        $attributes = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'permission_ids' => ['sometimes', 'array'],
            'permission_ids.*' => ['integer', 'distinct', 'exists:permissions,id'],
        ]);
        $before = $this->roleData($role->load('permissions'));
        $role = DB::transaction(function () use ($role, $attributes, $request): Role {
            $role->fill(array_intersect_key($attributes, array_flip(['name', 'description'])))->save();
            if (array_key_exists('permission_ids', $attributes)) {
                $this->syncRolePermissions($role, $attributes['permission_ids']);
            }
            $role->load('permissions');
            $this->audit->record('role.updated', 'roles', $role, $request->user(), oldValues: $before, newValues: $this->roleData($role));

            return $role;
        });

        return ApiResponse::success('Role updated successfully.', ['role' => $this->roleData($role)]);
    }

    public function destroyRole(Request $request, Role $role): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.roles.manage');
        abort_if(in_array($role->slug, ['platform-owner', 'shop-owner', 'customer'], true), 403);
        abort_if($role->userAssignments()->exists(), 409, 'A role assigned to users cannot be deleted.');
        $before = $this->roleData($role->load('permissions'));
        DB::transaction(function () use ($role, $request, $before): void {
            $role->permissions()->detach();
            $role->delete();
            $this->audit->record('role.deleted', 'roles', $role, $request->user(), oldValues: $before);
        });

        return ApiResponse::success('Role deleted successfully.');
    }

    public function permissions(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.roles.manage');
        $permissions = Permission::query()->orderBy('module')->orderBy('slug')->paginate($this->perPage($request));

        return ApiResponse::paginated('Platform permissions retrieved successfully.', $permissions, static fn (Permission $permission): array => [
            'id' => $permission->getKey(),
            'name' => $permission->name,
            'slug' => $permission->slug,
            'module' => $permission->module,
            'description' => $permission->description,
        ]);
    }

    public function storePermission(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.roles.manage');
        $attributes = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:150', 'regex:/\A[a-zA-Z0-9._-]+\z/', 'unique:permissions,slug'],
            'module' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $permission = Permission::query()->create($attributes);
        $this->audit->record('permission.created', 'permissions', $permission, $request->user(), newValues: $attributes);

        return ApiResponse::success('Permission created successfully.', [
            'permission' => [
                'id' => $permission->getKey(),
                'name' => $permission->name,
                'slug' => $permission->slug,
                'module' => $permission->module,
            ],
        ], status: 201);
    }

    public function updatePermission(Request $request, Permission $permission): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.roles.manage');
        $attributes = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'module' => ['sometimes', 'required', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        $before = $permission->only(['name', 'slug', 'module', 'description']);
        $permission->fill($attributes)->save();
        $this->audit->record(
            'permission.updated',
            'permissions',
            $permission,
            $request->user(),
            oldValues: $before,
            newValues: $permission->only(['name', 'slug', 'module', 'description']),
        );

        return ApiResponse::success('Permission updated successfully.', [
            'permission' => $permission->only(['id', 'name', 'slug', 'module', 'description']),
        ]);
    }

    public function destroyPermission(Request $request, Permission $permission): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.roles.manage');
        abort_if($permission->roles()->exists(), 409, 'A permission assigned to a role cannot be deleted.');
        $before = $permission->only(['name', 'slug', 'module', 'description']);
        DB::transaction(function () use ($permission, $request, $before): void {
            $this->audit->record('permission.deleted', 'permissions', $permission, $request->user(), oldValues: $before);
            $permission->delete();
        });

        return ApiResponse::success('Permission deleted successfully.');
    }

    public function settings(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.settings.manage');
        $settings = SystemSetting::query()->orderBy('key')->get();

        return ApiResponse::success('Platform settings retrieved successfully.', [
            'settings' => $settings->map(fn (SystemSetting $setting): array => $this->settingData($setting))->all(),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.settings.manage');
        $attributes = $request->validate([
            'settings' => ['required', 'array', 'min:1'],
            'settings.*.key' => ['required', 'string', 'max:150'],
            'settings.*.value' => ['present'],
            'settings.*.type' => ['required', Rule::enum(SettingType::class)],
            'settings.*.description' => ['nullable', 'string', 'max:1000'],
        ]);
        $settings = DB::transaction(function () use ($attributes, $request) {
            foreach ($attributes['settings'] as $item) {
                $setting = SystemSetting::query()->where('key', $item['key'])->first();
                $old = $setting ? $this->settingData($setting) : null;
                $type = SettingType::from($item['type']);
                $value = $this->serializeSettingValue($item['value'], $type);
                $setting = SystemSetting::query()->updateOrCreate(
                    ['key' => $item['key']],
                    ['value' => $value, 'type' => $type, 'description' => $item['description'] ?? null],
                );
                $this->audit->record('setting.updated', 'settings', $setting, $request->user(), oldValues: $old, newValues: $this->settingData($setting));
            }

            return SystemSetting::query()->orderBy('key')->get();
        });

        return ApiResponse::success('Platform settings updated successfully.', [
            'settings' => $settings->map(fn (SystemSetting $setting): array => $this->settingData($setting))->all(),
        ]);
    }

    public function reports(Request $request): JsonResponse
    {
        $this->authorizePlatform($request, 'platform.dashboard.view');
        $validated = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);
        $from = $validated['from'] ?? now()->startOfMonth()->toDateString();
        $to = $validated['to'] ?? now()->toDateString();

        return ApiResponse::success('Platform report retrieved successfully.', [
            'from' => $from,
            'to' => $to,
            'shops_created' => Shop::query()->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])->count(),
            'users_registered' => User::query()->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])->count(),
            'subscriptions_by_status' => Subscription::query()
                ->select('status', DB::raw('COUNT(*) as count'))
                ->groupBy('status')->pluck('count', 'status'),
        ]);
    }

    private function authorizePlatform(Request $request, string $permission): void
    {
        abort_unless($request->user()?->hasPermission($permission), 403);
    }

    private function perPage(Request $request): int
    {
        return min(max((int) $request->query('per_page', 20), 1), 100);
    }

    private function syncRolePermissions(Role $role, array $permissionIds): void
    {
        $permissionIds = array_map('intval', $permissionIds);
        $platformPermissionIds = Permission::query()->where('slug', 'like', 'platform.%')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($role->slug !== 'platform-owner' && array_intersect($permissionIds, $platformPermissionIds)) {
            abort(422, 'Platform permissions can only be assigned to the Platform Owner role.');
        }
        $role->permissions()->sync($permissionIds);
    }

    /** @return array<string, mixed> */
    private function roleData(Role $role): array
    {
        return [
            'id' => $role->getKey(),
            'name' => $role->name,
            'slug' => $role->slug,
            'description' => $role->description,
            'permission_ids' => $role->permissions->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     *
/** @throws JsonException
     */
    private function settingData(SystemSetting $setting): array
    {
        return [
            'key' => $setting->key,
            'value' => $setting->typedValue(),
            'type' => $setting->type->value,
            'description' => $setting->description,
        ];
    }

    /**
     * @throws JsonException
     */
    private function serializeSettingValue(mixed $value, SettingType $type): ?string
    {
        return match ($type) {
            SettingType::String => is_string($value)
                ? $value
                : throw ValidationException::withMessages(['settings' => ['A string setting value is invalid.']]),
            SettingType::Integer => $this->integerValue($value),
            SettingType::Decimal => is_numeric($value)
                ? (string) $value
                : throw ValidationException::withMessages(['settings' => ['A decimal setting value is invalid.']]),
            SettingType::Boolean => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === null
                ? throw ValidationException::withMessages(['settings' => ['A boolean setting value is invalid.']])
                : (filter_var($value, FILTER_VALIDATE_BOOL) ? 'true' : 'false'),
            SettingType::Json => json_encode($value, JSON_THROW_ON_ERROR),
        };
    }

    private function integerValue(mixed $value): string
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false) {
            throw ValidationException::withMessages(['settings' => ['An integer setting value is invalid.']]);
        }

        return (string) $integer;
    }
}
