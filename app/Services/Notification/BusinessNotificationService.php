<?php

namespace App\Services\Notification;

use App\Models\Shop;
use App\Models\User;
use App\Notifications\BusinessEventEmailNotification;
use App\Notifications\BusinessEventNotification;

class BusinessNotificationService
{
    private const EVENTS = [
        'new_order',
        'order_status_changed',
        'payment_submitted',
        'payment_verified',
        'payment_rejected',
        'low_stock',
        'subscription_expiring',
        'subscription_expired',
        'domain_approved',
        'domain_rejected',
        'pos_session_closed',
    ];

    /** @param array<string, mixed> $context */
    public function notifyUser(
        User $user,
        string $event,
        string $title,
        string $message,
        ?int $shopId = null,
        ?string $url = null,
        array $context = [],
    ): void {
        $this->assertEvent($event);
        $this->send($user, $event, $title, $message, $shopId, $url, $context);
    }

    /**
     * @param  list<string>  $roles
     * @param  array<string, mixed>  $context
     */
    public function notifyShopTeam(
        Shop $shop,
        string $event,
        string $title,
        string $message,
        array $roles = ['shop-owner', 'shop-manager'],
        ?string $url = null,
        array $context = [],
    ): void {
        $this->assertEvent($event);
        $recipients = $shop->members()
            ->where('status', 'active')
            ->whereHas('user', fn ($query) => $query->whereNull('deleted_at'))
            ->where(function ($query) use ($shop, $roles): void {
                $query->where('user_id', $shop->owner_id)
                    ->orWhereHas('user.roleAssignments', function ($assignments) use ($shop, $roles): void {
                        $assignments->where('shop_id', $shop->getKey())
                            ->whereHas('role', fn ($role) => $role->whereIn('slug', $roles));
                    });
            })
            ->with('user')
            ->get()
            ->pluck('user')
            ->filter()
            ->unique(fn (User $user) => $user->getKey());

        $this->notifyUsers($recipients, $event, $title, $message, (int) $shop->getKey(), $url, $context);
    }

    /**
     * @param  iterable<User>  $users
     * @param  array<string, mixed>  $context
     */
    public function notifyUsers(
        iterable $users,
        string $event,
        string $title,
        string $message,
        ?int $shopId = null,
        ?string $url = null,
        array $context = [],
    ): void {
        $this->assertEvent($event);
        foreach ($users as $user) {
            $this->send($user, $event, $title, $message, $shopId, $url, $context);
        }
    }

    /** @param array<string, mixed> $context */
    private function send(
        User $user,
        string $event,
        string $title,
        string $message,
        ?int $shopId,
        ?string $url,
        array $context,
    ): void {
        $user->notify(new BusinessEventNotification($event, $title, $message, $shopId, $url, $context));
        if (is_string($user->email) && trim($user->email) !== '') {
            $user->notify(new BusinessEventEmailNotification($event, $title, $message, $shopId, $url, $context));
        }
    }

    private function assertEvent(string $event): void
    {
        if (! in_array($event, self::EVENTS, true)) {
            throw new \InvalidArgumentException('Unsupported business notification event.');
        }
    }
}
