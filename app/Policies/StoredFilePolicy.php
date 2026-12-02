<?php

namespace App\Policies;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Models\Shop;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;

class StoredFilePolicy
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function create(User $user, ?Shop $shop, string $category): bool
    {
        $fileCategory = FileCategory::tryFrom($category);
        if (! $fileCategory || ! $fileCategory->isUploadable()) {
            return false;
        }

        if ($fileCategory === FileCategory::PaymentProof) {
            return false;
        }

        if (! $shop) {
            return match ($fileCategory) {
                FileCategory::CustomerDocument => $user->hasPermission('customer.profile.update'),
                default => false,
            };
        }

        if (
            $fileCategory === FileCategory::CustomerDocument
            && $user->hasPermission('customer.profile.update')
        ) {
            return true;
        }

        return $this->authorization->isShopMember($user, $shop)
            && $user->hasPermission($fileCategory->requiredPermission(), $shop);
    }

    public function view(User $user, StoredFile $file): bool
    {
        if ($file->visibility === FileVisibility::Public) {
            return true;
        }

        if (! $file->shop_id) {
            return (int) $file->uploaded_by === (int) $user->getKey();
        }

        if ($this->isCustomerOwnedUpload($user, $file)) {
            return true;
        }

        $shop = $file->shop;

        if ($shop === null || ! $this->authorization->isShopMember($user, $shop)) {
            return false;
        }

        if ($file->category === FileCategory::PaymentProof) {
            return $user->hasPermission('payments.view', $shop)
                || $user->hasPermission('payments.verify', $shop);
        }

        return $user->hasPermission($file->category->requiredPermission(), $shop);
    }

    public function delete(User $user, StoredFile $file): bool
    {
        if ($file->category === FileCategory::PaymentProof) {
            return false;
        }

        if (! $file->shop_id) {
            return (int) $file->uploaded_by === (int) $user->getKey();
        }

        if ($this->isCustomerOwnedUpload($user, $file)) {
            return true;
        }

        $shop = $file->shop;

        if ($shop === null || ! $this->authorization->isShopMember($user, $shop)) {
            return false;
        }

        if ($file->category === FileCategory::PaymentProof) {
            return $user->hasPermission('payments.verify', $shop);
        }

        return $user->hasPermission($file->category->requiredPermission(), $shop);
    }

    private function isCustomerOwnedUpload(User $user, StoredFile $file): bool
    {
        if ((int) $file->uploaded_by !== (int) $user->getKey()) {
            return false;
        }

        return match ($file->category) {
            FileCategory::CustomerDocument => $user->hasPermission('customer.profile.update'),
            FileCategory::PaymentProof => $user->hasPermission('customer.orders.create'),
            default => false,
        };
    }
}
