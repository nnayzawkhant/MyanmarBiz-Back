<?php

namespace App\Policies;

use App\Models\Shop;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;

class ShopPolicy
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function viewAny(User $user): bool
    {
        return $this->platformPermission($user, 'platform.shops.view');
    }

    public function view(User $user, Shop $shop): bool
    {
        return $this->platformPermission($user, 'platform.shops.view')
            || $user->hasPermission('shop.dashboard.view', $shop);
    }

    public function create(User $user): bool
    {
        return $this->platformPermission($user, 'platform.shops.create');
    }

    public function update(User $user, Shop $shop): bool
    {
        return $this->platformPermission($user, 'platform.shops.update')
            || ($this->authorization->isShopMember($user, $shop)
                && $user->hasPermission('shop.settings.update', $shop));
    }

    public function delete(User $user, Shop $shop): bool
    {
        return $this->platformPermission($user, 'platform.shops.delete');
    }

    public function viewSettings(User $user, Shop $shop): bool
    {
        return $this->authorization->isShopMember($user, $shop)
            && ($user->hasPermission('shop.settings.view', $shop)
                || $user->hasPermission('shop.settings.update', $shop));
    }

    public function updateSettings(User $user, Shop $shop): bool
    {
        return $this->authorization->isShopMember($user, $shop)
            && $user->hasPermission('shop.settings.update', $shop);
    }

    private function platformPermission(User $user, string $permission): bool
    {
        return $user->hasRole('platform-owner')
            && $user->hasPermission($permission);
    }
}
