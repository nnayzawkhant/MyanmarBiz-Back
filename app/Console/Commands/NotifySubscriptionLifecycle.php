<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Services\Notification\BusinessNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NotifySubscriptionLifecycle extends Command
{
    protected $signature = 'subscriptions:notify-lifecycle';

    protected $description = 'Notify shop owners about expiring and expired subscriptions.';

    public function handle(BusinessNotificationService $notifications): int
    {
        $now = now();
        $this->notifyExpiring($notifications, $now);
        $this->expireDueSubscriptions($notifications, $now);

        return self::SUCCESS;
    }

    private function notifyExpiring(BusinessNotificationService $notifications, Carbon $now): void
    {
        Subscription::query()
            ->whereIn('status', ['trial', 'active'])
            ->whereNull('expiring_notified_at')
            ->where(function ($query) use ($now): void {
                $query->where(function ($trial) use ($now): void {
                    $trial->where('status', 'trial')
                        ->whereBetween('trial_ends_at', [$now, $now->copy()->addDays(7)]);
                })->orWhere(function ($active) use ($now): void {
                    $active->where('status', 'active')
                        ->where(function ($date) use ($now): void {
                            $date->whereBetween('ends_at', [$now, $now->copy()->addDays(7)])
                                ->orWhere(function ($fallback) use ($now): void {
                                    $fallback->whereNull('ends_at')
                                        ->whereBetween('next_billing_at', [$now, $now->copy()->addDays(7)]);
                                });
                        });
                });
            })
            ->whereHas('shop')
            ->whereHas('plan')
            ->with(['shop', 'plan'])
            ->chunkById(100, function ($subscriptions) use ($notifications): void {
                foreach ($subscriptions as $subscription) {
                    DB::transaction(function () use ($subscription, $notifications): void {
                        $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->getKey());
                        if ($locked->expiring_notified_at !== null
                            || ! $this->isExpiring($locked, now())) {
                            return;
                        }
                        $locked->expiring_notified_at = now();
                        $locked->save();

                        $planName = $subscription->plan->name;
                        $notifications->notifyShopTeam(
                            $subscription->shop,
                            'subscription_expiring',
                            'Subscription expiring soon',
                            "Your {$planName} plan is due to renew or expire soon.",
                            roles: ['shop-owner'],
                            url: '/api/v1/shop/subscription',
                            context: [
                                'subscription_id' => $subscription->getKey(),
                                'plan' => $planName,
                                'expires_at' => $subscription->trial_ends_at?->toISOString()
                                    ?? $subscription->ends_at?->toISOString()
                                    ?? $subscription->next_billing_at?->toISOString(),
                            ],
                        );
                    });
                }
            });
    }

    private function expireDueSubscriptions(BusinessNotificationService $notifications, Carbon $now): void
    {
        Subscription::query()
            ->whereIn('status', ['trial', 'active', 'past_due', 'expired'])
            ->whereNull('expired_notified_at')
            ->where(function ($query) use ($now): void {
                $query->where(function ($trial) use ($now): void {
                    $trial->where('status', 'trial')->where('trial_ends_at', '<=', $now);
                })->orWhere(function ($paid) use ($now): void {
                    $paid->whereIn('status', ['active', 'past_due'])
                        ->where(function ($date) use ($now): void {
                            $date->where('ends_at', '<=', $now)
                                ->orWhere(function ($fallback) use ($now): void {
                                    $fallback->whereNull('ends_at')->where('next_billing_at', '<=', $now);
                                });
                        });
                })->orWhere('status', 'expired');
            })
            ->whereHas('shop')
            ->whereHas('plan')
            ->with(['shop', 'plan'])
            ->chunkById(100, function ($subscriptions) use ($notifications, $now): void {
                foreach ($subscriptions as $subscription) {
                    DB::transaction(function () use ($subscription, $notifications, $now): void {
                        $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->getKey());
                        if ($locked->expired_notified_at !== null || ! $this->isDue($locked, $now)) {
                            return;
                        }

                        if ($locked->status === 'trial') {
                            $hasUnpaidPayment = $locked->payments()->whereIn('status', ['pending', 'failed'])->exists();
                            $locked->status = $hasUnpaidPayment ? 'past_due' : 'expired';
                        } elseif (in_array($locked->status, ['active', 'past_due'], true)) {
                            $locked->status = 'expired';
                        }
                        $locked->expired_notified_at = $now;
                        $locked->save();

                        $planName = $subscription->plan->name;
                        $notifications->notifyShopTeam(
                            $subscription->shop,
                            'subscription_expired',
                            'Subscription period ended',
                            "The current period for your {$planName} plan has ended.",
                            roles: ['shop-owner'],
                            url: '/api/v1/shop/subscription',
                            context: [
                                'subscription_id' => $subscription->getKey(),
                                'plan' => $planName,
                                'status' => $locked->status,
                            ],
                        );
                    });
                }
            });
    }

    private function isExpiring(Subscription $subscription, Carbon $now): bool
    {
        if (! in_array($subscription->status, ['trial', 'active'], true)) {
            return false;
        }

        $expiresAt = $subscription->status === 'trial'
            ? $subscription->trial_ends_at
            : ($subscription->ends_at ?? $subscription->next_billing_at);

        return $expiresAt !== null && $expiresAt->betweenIncluded($now, $now->copy()->addDays(7));
    }

    private function isDue(Subscription $subscription, Carbon $now): bool
    {
        if ($subscription->status === 'expired') {
            return true;
        }
        if ($subscription->status === 'trial') {
            return $subscription->trial_ends_at !== null && $subscription->trial_ends_at->lte($now);
        }
        if (in_array($subscription->status, ['active', 'past_due'], true)) {
            $expiresAt = $subscription->ends_at ?? $subscription->next_billing_at;

            return $expiresAt !== null && $expiresAt->lte($now);
        }

        return false;
    }
}
