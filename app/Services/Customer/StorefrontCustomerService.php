<?php

namespace App\Services\Customer;

use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class StorefrontCustomerService
{
    public function resolve(User $user, Shop $shop, bool $lock = false): ShopCustomer
    {
        if ($user->status !== UserStatus::Active || ! $user->hasPermission('customer.cart.manage')) {
            abort(403, 'An active customer account is required for this storefront action.');
        }

        $userQuery = User::query();
        if ($lock) {
            $userQuery->lockForUpdate();
        }
        $lockedUser = $userQuery->findOrFail($user->getKey());

        $customerQuery = Customer::withTrashed()->where('user_id', $lockedUser->getKey());
        if ($lock) {
            $customerQuery->lockForUpdate();
        }
        $customer = $customerQuery->first();

        if (! $customer) {
            $customer = Customer::query()->create(['user_id' => $lockedUser->getKey()]);
        } elseif ($customer->trashed()) {
            $customer->restore();
        }

        $relationshipQuery = ShopCustomer::withTrashed()
            ->where('shop_id', $shop->getKey())
            ->where('customer_id', $customer->getKey());
        if ($lock) {
            $relationshipQuery->lockForUpdate();
        }
        $relationship = $relationshipQuery->first();

        if ($relationship?->trashed()) {
            $relationship->restore();
        }

        if (! $relationship) {
            $relationship = ShopCustomer::query()->create([
                'shop_id' => $shop->getKey(),
                'customer_id' => $customer->getKey(),
                'customer_code' => $this->newCustomerCode($shop),
                'name' => $lockedUser->name,
                'phone' => $lockedUser->phone,
                'email' => $lockedUser->email,
                'status' => 'active',
                'total_orders' => 0,
                'total_spending' => '0.00',
            ]);
        }

        if ($relationship->status !== 'active') {
            throw ValidationException::withMessages([
                'customer' => ['This customer is not active for the current shop.'],
            ]);
        }

        return $relationship;
    }

    private function newCustomerCode(Shop $shop): string
    {
        do {
            $code = 'CUS-'.strtoupper(bin2hex(random_bytes(6)));
        } while (ShopCustomer::withTrashed()
            ->where('shop_id', $shop->getKey())
            ->where('customer_code', $code)
            ->exists());

        return $code;
    }
}
