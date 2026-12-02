<?php

namespace App\Policies;

use App\Models\Shop;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;

class ExpensePolicy
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function manage(User $user, Shop $shop): bool
    {
        return $this->authorization->isShopMember($user, $shop)
            && $user->hasPermission('expenses.manage', $shop);
    }
}
