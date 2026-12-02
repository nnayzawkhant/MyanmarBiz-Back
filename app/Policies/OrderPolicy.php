<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\Shop;
use App\Models\User;

class OrderPolicy
{
    public function viewAny(User $user, Order|string|Shop|null $subject = null): bool
    {
        if ($subject instanceof Shop) {
            return $user->hasPermission('orders.view', $subject);
        }

        return $user->hasPermission('customer.orders.view');
    }

    public function view(User $user, Order|Shop $subject): bool
    {
        if ($subject instanceof Shop) {
            return $this->viewAny($user, $subject);
        }

        return $this->customerView($user, $subject)
            || $user->hasPermission('orders.view', $subject->shop);
    }

    public function create(User $user, Shop $shop): bool
    {
        return $user->hasPermission('orders.create', $shop);
    }

    public function update(User $user, Order|Shop $subject): bool
    {
        return $user->hasPermission('orders.update', $subject instanceof Order ? $subject->shop : $subject);
    }

    public function cancel(User $user, Order|Shop $subject): bool
    {
        return $subject instanceof Order
            ? $this->customerCancel($user, $subject)
            : $user->hasPermission('orders.cancel', $subject);
    }

    public function customerViewAny(User $user): bool
    {
        return $user->hasPermission('customer.orders.view');
    }

    public function customerView(User $user, Order $order): bool
    {
        return $user->hasPermission('customer.orders.view')
            && (int) $order->customer?->user_id === (int) $user->getKey();
    }

    public function customerCancel(User $user, Order $order): bool
    {
        return $user->hasPermission('customer.orders.cancel')
            && (int) $order->customer?->user_id === (int) $user->getKey();
    }

    public function shopViewAny(User $user, Shop $shop): bool
    {
        return $user->hasPermission('orders.view', $shop);
    }

    public function shopView(User $user, Order $order): bool
    {
        return $user->hasPermission('orders.view', $order->shop);
    }

    public function shopUpdateStatus(User $user, Order $order): bool
    {
        return $user->hasPermission('orders.update', $order->shop);
    }
}
