<?php

namespace App\Policies;

use App\Models\Inventory;
use App\Models\Shop;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;

class InventoryPolicy
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function viewAny(User $user, Shop $shop): bool
    {
        return $this->authorization->isShopMember($user, $shop)
            && $user->hasPermission('inventory.view', $shop);
    }

    public function view(User $user, Inventory $inventory): bool
    {
        return $this->authorization->isShopMember($user, $inventory->shop)
            && $user->hasPermission('inventory.view', $inventory->shop);
    }

    public function adjust(User $user, Shop $shop): bool
    {
        return $this->authorization->isShopMember($user, $shop)
            && $user->hasPermission('inventory.adjust', $shop);
    }

    public function viewTransactions(User $user, Shop $shop): bool
    {
        return $this->viewAny($user, $shop);
    }
}
