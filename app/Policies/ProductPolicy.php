<?php

namespace App\Policies;

use App\Models\Shop;
use App\Models\User;

class ProductPolicy
{
    public function viewAny(User $user, Shop $shop): bool
    {
        return $user->hasPermission('shop.products.view', $shop);
    }

    public function view(User $user, Shop $shop): bool
    {
        return $this->viewAny($user, $shop);
    }

    public function create(User $user, Shop $shop): bool
    {
        return $user->hasPermission('shop.products.create', $shop);
    }

    public function update(User $user, Shop $shop): bool
    {
        return $user->hasPermission('shop.products.update', $shop);
    }

    public function delete(User $user, Shop $shop): bool
    {
        return $user->hasPermission('shop.products.delete', $shop);
    }
}
