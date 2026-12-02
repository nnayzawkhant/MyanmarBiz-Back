<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;

class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('customer.orders.view');
    }

    public function view(User $user, Payment $payment): bool
    {
        return (int) $payment->customer?->user_id === (int) $user->getKey()
            && $user->hasPermission('customer.orders.view');
    }

    public function submitProof(User $user, Payment $payment): bool
    {
        return (int) $payment->customer?->user_id === (int) $user->getKey()
            && $user->hasPermission('customer.orders.create');
    }

    public function submitProofForOrder(User $user, Order $order): bool
    {
        return (int) $order->customer?->user_id === (int) $user->getKey()
            && $user->hasPermission('customer.orders.create');
    }

    public function shopViewProof(User $user, Payment $payment): bool
    {
        return $user->hasPermission('payments.view', $payment->order->shop);
    }

    public function shopView(User $user, Payment $payment): bool
    {
        return $user->hasPermission('payments.view', $payment->order->shop);
    }

    public function verify(User $user, Payment $payment): bool
    {
        return $user->hasPermission('payments.verify', $payment->order->shop);
    }
}
