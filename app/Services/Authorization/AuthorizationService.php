<?php

namespace App\Services\Authorization;

use App\Models\Permission;
use App\Models\Shop;
use App\Models\User;

class AuthorizationService
{
    public function isShopMember(User $user, Shop $shop): bool
    {
        return $shop->members()
            ->where('user_id', $user->getKey())
            ->where('status', 'active')
            ->exists();
    }

    public function hasRole(User $user, string $roleSlug, ?Shop $shop = null): bool
    {
        if ($this->isPlatformOwner($user) && ($shop !== null || $roleSlug === 'customer')) {
            return false;
        }

        $assignments = $user->roleAssignments()
            ->whereHas('role', fn ($query) => $query->where('slug', $roleSlug));

        if ($shop) {
            if (! $this->isShopMember($user, $shop)) {
                return false;
            }

            if ($roleSlug === 'shop-owner' && (int) $shop->owner_id !== (int) $user->getKey()) {
                return false;
            }

            return $assignments->where('shop_id', $shop->getKey())->exists();
        }

        return $assignments->whereNull('shop_id')->exists();
    }

    public function hasPermission(User $user, string $permissionSlug, ?Shop $shop = null): bool
    {
        $permission = Permission::query()->where('slug', $permissionSlug)->first();
        if (! $permission) {
            return false;
        }

        $assignments = $user->roleAssignments()
            ->whereHas('role.permissions', fn ($query) => $query->whereKey($permission->getKey()));

        if (
            str_starts_with($permission->slug, 'platform.')
            || str_starts_with($permission->slug, 'customer.')
            || str_starts_with($permission->slug, 'storefront.')
        ) {
            if (str_starts_with($permission->slug, 'platform.')
                && ! $this->isPlatformOwner($user)) {
                return false;
            }
            if (! str_starts_with($permission->slug, 'platform.') && $this->isPlatformOwner($user)) {
                return false;
            }

            return $assignments->whereNull('shop_id')->exists();
        }

        if ($this->isPlatformOwner($user) || ! $shop || ! $this->isShopMember($user, $shop)) {
            return false;
        }

        if ((int) $shop->owner_id !== (int) $user->getKey()) {
            $assignments->whereDoesntHave('role', fn ($query) => $query->where('slug', 'shop-owner'));
        }

        return $assignments->where('shop_id', $shop->getKey())->exists();
    }

    private function isPlatformOwner(User $user): bool
    {
        return $user->roleAssignments()
            ->whereNull('shop_id')
            ->whereHas('role', fn ($query) => $query->where('slug', 'platform-owner'))
            ->exists();
    }
}
