<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\User;
use App\Services\Notification\BusinessNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerNotificationsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        $this->seed();
    }

    public function test_customer_notifications_are_paginated_filtered_and_scoped_to_the_current_shop(): void
    {
        [$shop, $otherShop] = $this->createShops();
        $customer = $this->createCustomer();
        $token = $customer->createToken('customer-notifications')->plainTextToken;
        $notificationService = app(BusinessNotificationService::class);
        $notificationService->notifyUser(
            $customer,
            'new_order',
            'First order',
            'Placed.',
            $shop->id,
            '/api/v1/orders/1',
            ['order_id' => 1],
        );
        $notificationService->notifyUser(
            $customer,
            'payment_verified',
            'Payment verified',
            'Verified.',
            $shop->id,
            '/api/v1/payments/2',
            ['order_id' => 2],
        );
        $notificationService->notifyUser(
            $customer,
            'new_order',
            'Other shop order',
            'Placed.',
            $otherShop->id,
            '/api/v1/orders/3',
            ['order_id' => 3],
        );
        $notificationService->notifyUser(
            $customer,
            'new_order',
            'Shop team notification',
            'Received.',
            $shop->id,
            '/api/v1/shop/orders/4',
            ['order_id' => 4],
        );
        $readNotification = $customer->notifications()
            ->where('data->title', 'First order')
            ->firstOrFail();
        $readNotification->markAsRead();

        $this->withToken($token)
            ->getJson('http://fashion.myanmarbiz.com/api/v1/customer/notifications?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 1);

        $this->withToken($token)
            ->getJson('http://fashion.myanmarbiz.com/api/v1/customer/notifications?filter=unread')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.title', 'Payment verified');

        $this->withToken($token)
            ->getJson('http://fashion.myanmarbiz.com/api/v1/customer/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.count', 1);
    }

    public function test_customer_notification_read_actions_cannot_cross_shop_boundaries(): void
    {
        [$shop, $otherShop] = $this->createShops();
        $customer = $this->createCustomer();
        $token = $customer->createToken('customer-notifications')->plainTextToken;
        $notificationService = app(BusinessNotificationService::class);
        $notificationService->notifyUser(
            $customer,
            'new_order',
            'Shop order',
            'Placed.',
            $shop->id,
            '/api/v1/orders/1',
            ['order_id' => 1],
        );
        $notificationService->notifyUser(
            $customer,
            'new_order',
            'Other shop order',
            'Placed.',
            $otherShop->id,
            '/api/v1/orders/2',
            ['order_id' => 2],
        );
        $shopNotification = $customer->notifications()->where('data->shop_id', $shop->id)->firstOrFail();
        $otherShopNotification = $customer->notifications()->where('data->shop_id', $otherShop->id)->firstOrFail();

        $this->withToken($token)
            ->postJson("http://fashion.myanmarbiz.com/api/v1/customer/notifications/{$shopNotification->id}/read")
            ->assertOk();
        $this->withToken($token)
            ->postJson("http://fashion.myanmarbiz.com/api/v1/customer/notifications/{$otherShopNotification->id}/read")
            ->assertNotFound();

        $this->withToken($token)
            ->postJson('http://fashion.myanmarbiz.com/api/v1/customer/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 0);

        $this->assertNotNull($shopNotification->fresh()->read_at);
        $this->assertNull($otherShopNotification->fresh()->read_at);
    }

    public function test_customer_notification_lists_are_scoped_to_the_authenticated_customer(): void
    {
        [$shop] = $this->createShops();
        $customer = $this->createCustomer();
        $otherCustomer = $this->createCustomer();
        $token = $customer->createToken('customer-notifications')->plainTextToken;
        $notificationService = app(BusinessNotificationService::class);
        $notificationService->notifyUser(
            $customer,
            'new_order',
            'My order',
            'Placed.',
            $shop->id,
            '/api/v1/orders/1',
            ['order_id' => 1],
        );
        $notificationService->notifyUser(
            $otherCustomer,
            'new_order',
            'Another customer order',
            'Placed.',
            $shop->id,
            '/api/v1/orders/2',
            ['order_id' => 2],
        );

        $this->withToken($token)
            ->getJson('http://fashion.myanmarbiz.com/api/v1/customer/notifications')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.title', 'My order');
    }

    public function test_customer_notification_endpoints_require_a_customer_profile(): void
    {
        $this->createShops();
        $user = User::factory()->create();
        $token = $user->createToken('non-customer')->plainTextToken;

        $this->withToken($token)
            ->getJson('http://fashion.myanmarbiz.com/api/v1/customer/notifications')
            ->assertForbidden();
    }

    public function test_customer_notification_endpoints_require_authentication(): void
    {
        $this->createShops();

        $this->getJson('http://fashion.myanmarbiz.com/api/v1/customer/notifications')
            ->assertUnauthorized();
    }

    /**
     * @return array{Shop, Shop}
     */
    private function createShops(): array
    {
        $shop = Shop::factory()->active()->create();
        $otherShop = Shop::factory()->active()->create();

        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'fashion.myanmarbiz.com',
            'type' => 'subdomain',
        ]);
        ShopDomain::factory()->active()->create([
            'shop_id' => $otherShop->id,
            'domain' => 'home.myanmarbiz.com',
            'type' => 'subdomain',
        ]);

        return [$shop, $otherShop];
    }

    private function createCustomer(): User
    {
        $user = User::factory()->create();
        $user->customerProfile()->create();

        return $user;
    }
}
