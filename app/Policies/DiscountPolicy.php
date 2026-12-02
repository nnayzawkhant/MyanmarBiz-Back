<?php

namespace App\Policies;

use App\Models\Shop;
use App\Models\User;

class DiscountPolicy
{
    public function manage(User $user, Shop $shop): bool
    {
        return (int) $shop->owner_id === (int) $user->getKey()
            && $user->hasRole('shop-owner', $shop)
            && $user->hasPermission('discounts.manage', $shop);
    }
}
