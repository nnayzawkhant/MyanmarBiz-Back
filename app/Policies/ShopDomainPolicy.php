<?php

namespace App\Policies;

use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\User;

class ShopDomainPolicy
{
    public function viewAny(User $user, Shop $shop): bool
    {
        return $this->isOwner($user, $shop) && $user->hasPermission('shop.domains.manage', $shop);
    }

    public function create(User $user, Shop $shop): bool
    {
        return $this->viewAny($user, $shop);
    }

    public function provision(User $user, Shop $shop): bool
    {
        return $this->viewPlatformAny($user);
    }

    public function verify(User $user, ShopDomain $domain): bool
    {
        return $this->isOwner($user, $domain->shop) && $user->hasPermission('shop.domains.manage', $domain->shop);
    }

    public function viewPlatformAny(User $user): bool
    {
        return $user->hasRole('platform-owner') && $user->hasPermission('platform.domains.manage');
    }

    public function approve(User $user, ShopDomain $domain): bool
    {
        return $this->viewPlatformAny($user);
    }

    public function reject(User $user, ShopDomain $domain): bool
    {
        return $this->viewPlatformAny($user);
    }

    private function isOwner(User $user, Shop $shop): bool
    {
        return (int) $shop->owner_id === (int) $user->getKey()
            && $user->hasRole('shop-owner', $shop);
    }
}
