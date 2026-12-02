<?php

namespace App\Policies;

use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\User;

class CustomerPolicy
{
    public function viewAny(User $user, Shop $shop): bool
    {
        return $user->hasPermission('customers.view', $shop);
    }

    public function view(User $user, ShopCustomer $customer): bool
    {
        return $user->hasPermission('customers.view', $customer->shop);
    }

    public function create(User $user, Shop $shop): bool
    {
        return $user->hasPermission('customers.manage', $shop);
    }

    public function update(User $user, ShopCustomer $customer): bool
    {
        return $user->hasPermission('customers.manage', $customer->shop);
    }

    public function delete(User $user, ShopCustomer $customer): bool
    {
        return $this->update($user, $customer);
    }
}
