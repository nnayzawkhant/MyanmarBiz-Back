<?php

namespace App\Policies;

use App\Models\Shop;
use App\Models\User;

class PosPolicy
{
    public function view(User $user, Shop $shop): bool
    {
        return $user->hasPermission('pos.view', $shop);
    }

    public function create(User $user, Shop $shop): bool
    {
        return $user->hasPermission('pos.create', $shop);
    }

    public function refund(User $user, Shop $shop): bool
    {
        return $user->hasPermission('pos.refund', $shop);
    }

    public function close(User $user, Shop $shop): bool
    {
        return $user->hasPermission('pos.close', $shop);
    }
}
