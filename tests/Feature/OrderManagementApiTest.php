<?php

namespace Tests\Feature;

use App\Enums\InventoryTransactionType;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\ShopDomain;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Inventory\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class OrderManagementApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        config(['tenancy.allow_localhost_single_shop' => false]);
        $this->seed();
    }

    public function test_customer_can_list_and_view_only_their_own_orders_with_immutable_snapshots(): void
    {
        [$shop, $host] = $this->makeShop();
        [$customer, $shopCustomer] = $this->makeCustomer($shop);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'name' => 'Original product name',
            'sku' => 'ORDER-SNAPSHOT-1',
            'selling_price' => '20.00',
            'track_inventory' => false,
        ]);
        $order = $this->makeOrder($shop, $shopCustomer, $product, [
            'product_name' => 'Snapshot product name',
            'sku' => 'SNAPSHOT-SKU',
            'variant_options' => ['Size' => 'M'],
            'unit_price' => '18.50',
            'quantity' => '2.000',
            'discount' => '1.00',
            'subtotal' => '36.00',
        ]);
        [$otherCustomer, $otherProfile] = $this->makeCustomer($shop);
        $this->makeOrder($shop, $otherProfile, $product);
        $product->update(['name' => 'Changed current name', 'sku' => 'CHANGED-SKU', 'selling_price' => '99.00']);

        $token = $customer->createToken('orders', ['api'])->plainTextToken;
        $this->withToken($token)->getJson("http://{$host}/api/v1/orders?per_page=1&search={$order->order_number}&status=pending")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $order->id)
            ->assertJsonPath('data.0.can_customer_cancel', true)
            ->assertJsonPath('data.0.items.0.product_name', 'Snapshot product name')
            ->assertJsonPath('data.0.items.0.sku', 'SNAPSHOT-SKU')
            ->assertJsonPath('data.0.items.0.variant.Size', 'M')
            ->assertJsonPath('data.0.items.0.unit_price', '18.50')
            ->assertJsonPath('data.0.items.0.discount', '1.00')
            ->assertJsonPath('data.0.items.0.subtotal', '36.00')
            ->assertJsonPath('data.0.status_history.0.to_status', 'pending');

        $this->withToken($token)->getJson("http://{$host}/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.order.id', $order->id)
            ->assertJsonPath('data.order.items.0.product_name', 'Snapshot product name')
            ->assertJsonPath('data.order.pricing.grand_total', '36.00');

        $this->expectException(LogicException::class);
        $order->total = '0.01';
        $order->save();
    }

    public function test_customer_can_cancel_pending_order_and_release_reserved_stock_with_history(): void
    {
        [$shop, $host] = $this->makeShop();
        [$customer, $shopCustomer] = $this->makeCustomer($shop);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => true,
        ]);
        $order = $this->makeOrder($shop, $shopCustomer, $product, ['quantity' => '2.000']);
        app(InventoryService::class)->recordChange(
            $product,
            null,
            InventoryTransactionType::OpeningStock,
            '5.000',
            'Initial inventory',
        );
        app(InventoryService::class)->reserve(
            $product,
            null,
            '2.000',
            'Order reservation',
            'order',
            $order->id,
            $customer,
        );
        $token = $customer->createToken('orders', ['api'])->plainTextToken;

        $this->withToken($token)->postJson("http://{$host}/api/v1/orders/{$order->id}/cancel", [
            'reason' => 'Customer changed their mind.',
        ])->assertOk()
            ->assertJsonPath('data.order.status', 'cancelled')
            ->assertJsonPath('data.order.status_history.1.from_status', 'pending')
            ->assertJsonPath('data.order.status_history.1.to_status', 'cancelled')
            ->assertJsonPath('data.order.status_history.1.source', 'customer')
            ->assertJsonPath('data.order.status_history.1.note', 'Customer changed their mind.');

        $this->assertDatabaseHas('inventories', [
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => '5.000',
            'reserved_quantity' => '0.000',
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'reference_type' => 'order',
            'reference_id' => $order->id,
            'type' => 'reservation_release',
            'reserved_quantity_change' => '-2.000',
        ]);
    }

    public function test_customer_cannot_read_or_cancel_another_customers_order_or_cancel_late_orders(): void
    {
        [$shop, $host] = $this->makeShop();
        [$customerA, $profileA] = $this->makeCustomer($shop);
        [, $profileB] = $this->makeCustomer($shop);
        $product = Product::factory()->active()->create(['shop_id' => $shop->id, 'track_inventory' => false]);
        $order = $this->makeOrder($shop, $profileB, $product);
        $ownOrder = $this->makeOrder($shop, $profileA, $product);
        $token = $customerA->createToken('orders', ['api'])->plainTextToken;

        $this->withToken($token)->getJson("http://{$host}/api/v1/orders/{$order->id}")->assertNotFound();
        $this->withToken($token)->postJson("http://{$host}/api/v1/orders/{$order->id}/cancel")->assertNotFound();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending']);

        $ownOrder->status = OrderStatus::Shipping;
        $ownOrder->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("http://{$host}/api/v1/orders/{$ownOrder->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_customer_orders_are_scoped_to_the_current_shop_domain(): void
    {
        [$shopA, $hostA] = $this->makeShop();
        [$shopB, $hostB] = $this->makeShop();
        [$customerA, $shopCustomerA] = $this->makeCustomer($shopA);
        $shopCustomerB = ShopCustomer::query()->create([
            'shop_id' => $shopB->id,
            'customer_id' => $shopCustomerA->customer_id,
            'customer_code' => 'CUS-'.strtoupper(str()->random(8)),
            'name' => $shopCustomerA->name,
            'phone' => $shopCustomerA->phone,
            'email' => $shopCustomerA->email,
            'status' => 'active',
            'total_orders' => 0,
            'total_spending' => '0.00',
        ]);
        $productA = Product::factory()->active()->create(['shop_id' => $shopA->id, 'track_inventory' => false]);
        $productB = Product::factory()->active()->create(['shop_id' => $shopB->id, 'track_inventory' => false]);
        $orderA = $this->makeOrder($shopA, $shopCustomerA, $productA);
        $orderB = $this->makeOrder($shopB, $shopCustomerB, $productB);
        $token = $customerA->createToken('tenant-orders', ['api'])->plainTextToken;

        $this->withToken($token)->getJson("http://{$hostA}/api/v1/orders")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $orderA->id);
        $this->withToken($token)->getJson("http://{$hostA}/api/v1/orders/{$orderB->id}")
            ->assertNotFound();
        $this->withToken($token)->postJson("http://{$hostA}/api/v1/orders/{$orderB->id}/cancel")
            ->assertNotFound();
        $this->withToken($token)->getJson("http://{$hostB}/api/v1/orders/{$orderB->id}")
            ->assertOk()
            ->assertJsonPath('data.order.id', $orderB->id);
    }

    public function test_shop_can_list_and_progress_only_its_own_orders(): void
    {
        [$shopA, $hostA, $ownerA, $tokenA] = $this->makeShopOwner();
        [$shopB, , , $tokenB] = $this->makeShopOwner();
        [, $profileA] = $this->makeCustomer($shopA);
        [, $profileB] = $this->makeCustomer($shopB);
        $productA = Product::factory()->active()->create(['shop_id' => $shopA->id, 'track_inventory' => false]);
        $productB = Product::factory()->active()->create(['shop_id' => $shopB->id, 'track_inventory' => false]);
        $orderA = $this->makeOrder($shopA, $profileA, $productA);
        $orderB = $this->makeOrder($shopB, $profileB, $productB);
        $paymentA = Payment::query()->create([
            'shop_id' => $shopA->id,
            'order_id' => $orderA->id,
            'customer_id' => $orderA->customer_id,
            'method' => 'cash_on_delivery',
            'status' => 'pending',
            'currency' => $orderA->currency,
            'amount' => $orderA->total,
            'requires_proof' => false,
        ]);

        $this->withToken($tokenA)->getJson("http://{$hostA}/api/v1/shop/orders")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $orderA->id);
        $this->withToken($tokenA)->getJson("http://{$hostA}/api/v1/shop/orders/{$orderB->id}")
            ->assertNotFound();

        $this->withToken($tokenA)->putJson("http://{$hostA}/api/v1/shop/orders/{$orderA->id}/status", [
            'status' => 'confirmed',
            'note' => 'Payment method confirmed.',
        ])->assertOk()
            ->assertJsonPath('data.order.status', 'confirmed')
            ->assertJsonPath('data.order.status_history.1.to_status', 'confirmed')
            ->assertJsonPath('data.order.status_history.1.source', 'shop');

        $this->withToken($tokenA)->putJson("http://{$hostA}/api/v1/shop/orders/{$orderA->id}/status", [
            'status' => 'delivered',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        foreach ([
            'processing',
            'ready_to_ship',
            'shipping',
            'delivered',
            'completed',
            'returned',
            'refunded',
        ] as $status) {
            $this->app['auth']->forgetGuards();
            if ($status === 'completed') {
                $this->withToken($tokenA)->putJson("http://{$hostA}/api/v1/shop/orders/{$orderA->id}/status", [
                    'status' => 'completed',
                ])->assertUnprocessable()
                    ->assertJsonValidationErrors(['status']);
                $this->postJson("http://{$hostA}/api/v1/shop/payments/{$paymentA->id}/collect-cod")
                    ->assertOk()
                    ->assertJsonPath('data.payment.status', 'paid')
                    ->assertJsonPath('data.payment.cod_amount_due', '0.00');
                $this->app['auth']->forgetGuards();
            }
            $this->withToken($tokenA)->putJson("http://{$hostA}/api/v1/shop/orders/{$orderA->id}/status", [
                'status' => $status,
            ])->assertOk()
                ->assertJsonPath('data.order.status', $status);
        }

        $this->assertSame(9, $orderA->statusHistories()->count());
        $this->withToken($tokenB)->getJson('/api/v1/shop/orders')->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $orderB->id, 'shop_id' => $shopB->id]);
    }

    public function test_bank_transfer_order_requires_verified_proof_before_confirmation(): void
    {
        [$shop, $host, , $ownerToken] = $this->makeShopOwner();
        [, $profile] = $this->makeCustomer($shop);
        $product = Product::factory()->active()->create(['shop_id' => $shop->id, 'track_inventory' => false]);
        $order = $this->makeOrder($shop, $profile, $product, [], 'bank_transfer');
        $payment = Payment::query()->create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'customer_id' => $order->customer_id,
            'method' => 'bank_transfer',
            'status' => 'submitted',
            'currency' => $order->currency,
            'amount' => $order->total,
            'requires_proof' => true,
        ]);

        $this->withToken($ownerToken)->putJson("http://{$host}/api/v1/shop/orders/{$order->id}/status", [
            'status' => 'confirmed',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->withToken($ownerToken)->postJson("http://{$host}/api/v1/shop/payments/{$payment->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'verified');
        $this->withToken($ownerToken)->putJson("http://{$host}/api/v1/shop/orders/{$order->id}/status", [
            'status' => 'confirmed',
        ])->assertOk()
            ->assertJsonPath('data.order.status', 'confirmed');
    }

    public function test_deposit_order_collects_only_the_remaining_cod_balance_when_delivered(): void
    {
        [$shop, $host, , $ownerToken] = $this->makeShopOwner();
        [, $profile] = $this->makeCustomer($shop);
        $product = Product::factory()->active()->create(['shop_id' => $shop->id, 'track_inventory' => false]);
        $order = $this->makeOrder($shop, $profile, $product, [], 'deposit_cod');
        $payment = Payment::query()->create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'customer_id' => $order->customer_id,
            'method' => 'deposit_cod',
            'status' => 'verified',
            'currency' => $order->currency,
            'amount' => '25.00',
            'requires_proof' => true,
        ]);
        DB::table('orders')->where('id', $order->id)->update(['status' => 'delivered']);

        $this->withToken($ownerToken)
            ->postJson("http://{$host}/api/v1/shop/payments/{$payment->id}/collect-cod")
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'paid')
            ->assertJsonPath('data.payment.cod_collected_amount', '75.00')
            ->assertJsonPath('data.payment.cod_amount_due', '0.00');

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'payment_status' => 'paid']);
    }

    public function test_platform_owner_cannot_access_shop_order_records(): void
    {
        [$shop, , $owner, $tokenOwner] = $this->makeShopOwner();
        [, $profile] = $this->makeCustomer($shop);
        $product = Product::factory()->active()->create(['shop_id' => $shop->id, 'track_inventory' => false]);
        $order = $this->makeOrder($shop, $profile, $product);
        $platformOwner = User::factory()->create();
        UserRole::query()->create([
            'user_id' => $platformOwner->id,
            'role_id' => Role::query()->where('slug', 'platform-owner')->value('id'),
            'shop_id' => null,
        ]);
        $platformToken = $platformOwner->createToken('platform', ['api'])->plainTextToken;

        $this->withToken($platformToken)->getJson('/api/v1/platform/orders?shop_id='.$shop->id)
            ->assertNotFound();
        $this->withToken($platformToken)->getJson("/api/v1/platform/orders/{$order->id}")
            ->assertNotFound();
        $this->withToken($platformToken)->putJson("/api/v1/shop/orders/{$order->id}/status", [
            'status' => 'confirmed',
        ])->assertNotFound();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending']);

        $user = User::factory()->create();
        $userToken = $user->createToken('no-order-permission', ['api'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($userToken)->getJson('/api/v1/platform/orders')->assertNotFound();
        $this->assertNotSame($owner->id, $platformOwner->id);
    }

    public function test_shop_cannot_mutate_order_pricing_or_order_item_snapshots(): void
    {
        [$shop] = $this->makeShop();
        [, $profile] = $this->makeCustomer($shop);
        $product = Product::factory()->active()->create(['shop_id' => $shop->id, 'track_inventory' => false]);
        $order = $this->makeOrder($shop, $profile, $product);
        $item = $order->items()->firstOrFail();

        try {
            $item->unit_price = '0.01';
            $item->save();
            $this->fail('Order item snapshots must not be mutable.');
        } catch (LogicException $exception) {
            $this->assertSame('Order item snapshots are immutable.', $exception->getMessage());
        }

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'subtotal' => '100.00', 'total' => '100.00']);
        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'unit_price' => '100.00']);
    }

    private function makeShop(): array
    {
        $shop = Shop::factory()->active()->create();
        $host = 'orders-'.$shop->id.'.myanmarbiz.com';
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => $host,
            'type' => 'subdomain',
        ]);

        return [$shop, $host];
    }

    private function makeShopOwner(): array
    {
        $owner = User::factory()->create();
        [$shop, $host] = $this->makeShop();
        $shop->update(['owner_id' => $owner->id]);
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

        return [$shop, $host, $owner, $owner->createToken('shop', ['api'])->plainTextToken];
    }

    private function makeCustomer(Shop $shop): array
    {
        $user = User::factory()->create();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => Role::query()->where('slug', 'customer')->value('id'),
            'shop_id' => null,
        ]);
        $customer = Customer::query()->create(['user_id' => $user->id]);
        $shopCustomer = ShopCustomer::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $customer->id,
            'customer_code' => 'CUS-'.strtoupper(str()->random(8)),
            'name' => $user->name,
            'phone' => $user->phone,
            'email' => $user->email,
            'status' => 'active',
            'total_orders' => 0,
            'total_spending' => '0.00',
        ]);

        return [$user, $shopCustomer];
    }

    private function makeOrder(
        Shop $shop,
        ShopCustomer $shopCustomer,
        Product $product,
        array $itemAttributes = [],
        string $paymentMethod = 'cash_on_delivery',
    ): Order {
        $defaults = [
            'product_name' => $product->name,
            'sku' => $product->sku,
            'variant_options' => null,
            'quantity' => '1.000',
            'unit_price' => '100.00',
            'discount' => '0.00',
            'subtotal' => '100.00',
        ];
        $item = array_merge($defaults, $itemAttributes);
        $order = Order::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $shopCustomer->customer_id,
            'shop_customer_id' => $shopCustomer->id,
            'discount_id' => null,
            'order_number' => 'ORD-'.strtoupper(str()->random(10)),
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => $paymentMethod,
            'currency' => $shop->currency,
            'subtotal' => $item['subtotal'],
            'discount_total' => '0.00',
            'shipping_fee' => '0.00',
            'tax_total' => '0.00',
            'total' => $item['subtotal'],
            'discount_code' => null,
            'shipping_address' => ['address_line_1' => 'Main Road'],
            'customer_name' => $shopCustomer->name,
            'customer_phone' => $shopCustomer->phone,
            'customer_email' => $shopCustomer->email,
            'placed_at' => now(),
        ]);
        $order->items()->create([
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'product_variant_id' => null,
            ...$item,
        ]);
        $order->statusHistories()->create([
            'shop_id' => $shop->id,
            'from_status' => null,
            'to_status' => OrderStatus::Pending,
            'source' => 'checkout',
            'note' => 'Order placed.',
        ]);

        return $order->refresh();
    }
}
