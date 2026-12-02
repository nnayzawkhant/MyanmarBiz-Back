<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;

class ProductVariantPolicy
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function viewAny(User $user, Product $product): bool
    {
        return $this->authorization->isShopMember($user, $product->shop)
            && $user->hasPermission('shop.products.view', $product->shop);
    }

    public function create(User $user, Product $product): bool
    {
        return $this->authorization->isShopMember($user, $product->shop)
            && $user->hasPermission('shop.products.update', $product->shop);
    }

    public function update(User $user, Product $product): bool
    {
        return $this->create($user, $product);
    }

    public function delete(User $user, Product $product): bool
    {
        return $this->create($user, $product);
    }
}
