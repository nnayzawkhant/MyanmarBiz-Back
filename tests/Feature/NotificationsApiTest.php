<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Notification\BusinessNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class NotificationsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_notifications_are_persisted_immediately_and_email_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();

        app(BusinessNotificationService::class)->notifyUser(
            $user,
            'new_order',
            'New order',
            'An order was placed.',
            12,
            '/api/v1/orders/99',
            ['order_id' => 99],
        );

        $notification = $user->notifications()->sole();
        $this->assertSame('new_order', $notification->data['event']);
        $this->assertSame(12, $notification->data['shop_id']);
        $this->assertSame(['order_id' => 99], $notification->data['context']);
        Queue::assertPushed(
            SendQueuedNotifications::class,
            fn (SendQueuedNotifications $job): bool => $job->queue === 'notifications'
                && $job->afterCommit === true,
        );
    }

    public function test_users_can_read_only_their_own_notifications_and_mark_them_read(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        app(BusinessNotificationService::class)->notifyUser($user, 'new_order', 'Order', 'Placed.');
        app(BusinessNotificationService::class)->notifyUser($otherUser, 'new_order', 'Order', 'Placed.');
        $notification = $user->notifications()->sole();
        $otherNotification = $otherUser->notifications()->sole();
        $token = $user->createToken('notifications')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.type', 'new_order')
            ->assertJsonPath('data.0.title', 'Order');

        $this->withToken($token)->postJson("/api/v1/notifications/{$otherNotification->id}/read")
            ->assertNotFound();
        $this->assertNull($otherNotification->fresh()->read_at);

        $this->withToken($token)->postJson("/api/v1/notifications/{$notification->id}/read")
            ->assertOk()
            ->assertJsonPath('data.id', $notification->id);
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_rolled_back_events_remove_database_notification_and_defer_email_until_commit(): void
    {
        Queue::fake();
        $user = User::factory()->create();

        try {
            DB::transaction(function () use ($user): void {
                app(BusinessNotificationService::class)->notifyUser(
                    $user,
                    'new_order',
                    'New order',
                    'An order was placed.',
                );
                throw new \RuntimeException('Rollback test.');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Rollback test.', $exception->getMessage());
        }

        $this->assertSame(0, $user->notifications()->count());
        Queue::assertPushed(
            SendQueuedNotifications::class,
            fn (SendQueuedNotifications $job): bool => $job->afterCommit === true,
        );
    }

    public function test_mark_all_read_updates_only_the_authenticated_users_notifications(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        app(BusinessNotificationService::class)->notifyUser($user, 'low_stock', 'Low stock', 'Stock is low.');
        app(BusinessNotificationService::class)->notifyUser($otherUser, 'low_stock', 'Low stock', 'Stock is low.');
        $otherNotification = $otherUser->notifications()->sole();
        $token = $user->createToken('notifications')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 1);
        $this->assertNotNull($user->notifications()->sole()->read_at);
        $this->assertNull($otherNotification->fresh()->read_at);
    }

    public function test_subscription_lifecycle_notifications_are_idempotent_and_expire_due_trials(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $shop = Shop::factory()->active()->create(['owner_id' => $owner->id]);
        $shop->members()->create([
            'user_id' => $owner->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::query()->create([
            'user_id' => $owner->id,
            'role_id' => Role::query()->where('slug', 'shop-owner')->value('id'),
            'shop_id' => $shop->id,
        ]);
        $subscription = Subscription::query()->create([
            'shop_id' => $shop->id,
            'subscription_plan_id' => SubscriptionPlan::query()->where('slug', 'starter')->value('id'),
            'status' => 'trial',
            'trial_ends_at' => now()->addDays(5),
            'starts_at' => now(),
        ]);

        $this->artisan('subscriptions:notify-lifecycle')->assertSuccessful();
        $this->artisan('subscriptions:notify-lifecycle')->assertSuccessful();
        $this->assertSame(
            1,
            $owner->notifications()->where('data->event', 'subscription_expiring')->count(),
        );

        $subscription->update(['trial_ends_at' => now()->subMinute()]);
        $this->artisan('subscriptions:notify-lifecycle')->assertSuccessful();
        $this->artisan('subscriptions:notify-lifecycle')->assertSuccessful();

        $this->assertSame('expired', $subscription->fresh()->status);
        $this->assertNotNull($subscription->fresh()->expired_notified_at);
        $this->assertSame(
            1,
            $owner->notifications()->where('data->event', 'subscription_expired')->count(),
        );
    }
}
