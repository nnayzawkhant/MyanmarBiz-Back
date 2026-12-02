<?php

namespace App\Policies;

use App\Models\Category;
use App\Models\Shop;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;

class CategoryPolicy
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function viewAny(User $user, Shop $shop): bool
    {
        return $this->authorization->isShopMember($user, $shop)
            && $user->hasPermission('shop.categories.view', $shop);
    }

    public function view(User $user, Category $category): bool
    {
        return $this->authorization->isShopMember($user, $category->shop)
            && $user->hasPermission('shop.categories.view', $category->shop);
    }

    public function create(User $user, Shop $shop): bool
    {
        return $this->authorization->isShopMember($user, $shop)
            && $user->hasPermission('shop.categories.manage', $shop);
    }

    public function update(User $user, Category $category): bool
    {
        return $this->authorization->isShopMember($user, $category->shop)
            && $user->hasPermission('shop.categories.manage', $category->shop);
    }

    public function delete(User $user, Category $category): bool
    {
        return $this->update($user, $category);
    }
}
