<?php

namespace Tests\Feature;

use App\Enums\InventoryTransactionType;
use App\Enums\SettingType;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Discount;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\ShopDomain;
use App\Models\ShopSetting;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Inventory\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StorefrontCheckoutApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        $this->seed();
    }

    public function test_checkout_calculates_prices_discount_shipping_and_tax_and_reserves_stock(): void
    {
        [$shop, $host] = $this->makeShop();
        [$user, $shopCustomer] = $this->makeCustomer($shop);
        $address = $this->makeAddress($shop, $shopCustomer);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'selling_price' => '10000.00',
            'track_inventory' => true,
        ]);
        app(InventoryService::class)->recordChange(
            $product,
            null,
            InventoryTransactionType::OpeningStock,
            '10.000',
            'Initial stock',
        );
        $this->makeCart($shop, $shopCustomer, $product, '2.000');
        $this->setting($shop, 'checkout.shipping_fee', '1000.00', SettingType::Decimal);
        $this->setting($shop, 'checkout.tax_rate', '5.00', SettingType::Decimal);
        $this->setting($shop, 'checkout.payment_options', json_encode([
            ['code' => 'cash_on_delivery', 'label' => 'Cash on delivery'],
        ], JSON_THROW_ON_ERROR), SettingType::Json);
        Discount::query()->create([
            'shop_id' => $shop->id,
            'code' => 'SAVE10',
            'type' => 'percentage',
            'value' => '10.00',
            'minimum_subtotal' => '100.00',
            'maximum_discount' => null,
            'usage_limit' => 5,
            'per_customer_limit' => 1,
            'usage_count' => 0,
            'status' => 'active',
        ]);

        $response = $this->checkout($host, $user, $address, 'checkout-success-1', [
            'discount_code' => 'save10',
        ])->assertCreated()
            ->assertJsonPath('data.order.status', 'pending')
            ->assertJsonPath('data.order.payment_status', 'pending')
            ->assertJsonPath('data.order.payment_method', 'cash_on_delivery')
            ->assertJsonPath('data.items.0.quantity', '2.000')
            ->assertJsonPath('data.items.0.unit_price', '10000.00')
            ->assertJsonPath('data.items.0.discount', '2000.00')
            ->assertJsonPath('data.pricing.subtotal', '20000.00')
            ->assertJsonPath('data.pricing.discount', '2000.00')
            ->assertJsonPath('data.pricing.shipping_fee', '1000.00')
            ->assertJsonPath('data.pricing.tax', '900.00')
            ->assertJsonPath('data.pricing.grand_total', '19900.00')
            ->assertJsonPath('data.payment_options.0.code', 'cash_on_delivery');

        $orderId = $response->json('data.order.id');
        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'shop_id' => $shop->id,
            'customer_id' => $shopCustomer->customer_id,
            'payment_status' => 'pending',
            'total' => '19900.00',
        ]);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId,
            'cost_price' => '10.00',
        ]);
        $this->assertDatabaseHas('payments', [
            'shop_id' => $shop->id,
            'order_id' => $orderId,
            'customer_id' => $shopCustomer->customer_id,
            'method' => 'cash_on_delivery',
            'status' => 'pending',
            'amount' => '19900.00',
        ]);
        $this->assertDatabaseHas('inventories', [
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => '10.000',
            'reserved_quantity' => '2.000',
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'type' => 'reservation',
            'reference_type' => 'order',
            'reference_id' => $orderId,
        ]);
        $this->assertDatabaseHas('discounts', ['code' => 'SAVE10', 'usage_count' => 1]);
        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_checkout_quote_returns_server_pricing_and_customer_owned_addresses(): void
    {
        [$shop, $host] = $this->makeShop();
        [$user, $shopCustomer] = $this->makeCustomer($shop);
        $address = $this->makeAddress($shop, $shopCustomer);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'selling_price' => '10000.00',
            'track_inventory' => false,
        ]);
        $this->makeCart($shop, $shopCustomer, $product, '2.000');
        $this->setting($shop, 'checkout.shipping_fee', '1000.00', SettingType::Decimal);
        $this->setting($shop, 'checkout.tax_rate', '5.00', SettingType::Decimal);

        $response = $this->withToken($user->createToken('checkout-options', ['api'])->plainTextToken)
            ->getJson("http://{$host}/api/v1/storefront/checkout")
            ->assertOk()
            ->assertJsonPath('data.addresses.0.id', $address->id)
            ->assertJsonPath('data.payment_options.0.code', 'cash_on_delivery')
            ->assertJsonPath('data.pricing.currency', $shop->currency)
            ->assertJsonPath('data.pricing.subtotal', '20000.00')
            ->assertJsonPath('data.pricing.shipping_fee', '1000.00')
            ->assertJsonPath('data.pricing.tax', '1000.00')
            ->assertJsonPath('data.pricing.grand_total', '22000.00');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('cart_items', 1);
        $this->assertNotEmpty($response->json('data.addresses'));
    }

    public function test_checkout_calculates_deposit_and_cod_balance_from_the_final_order_total(): void
    {
        [$shop, $host] = $this->makeShop();
        [$user, $shopCustomer] = $this->makeCustomer($shop);
        $address = $this->makeAddress($shop, $shopCustomer);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'selling_price' => '10000.00',
            'track_inventory' => false,
        ]);
        $this->makeCart($shop, $shopCustomer, $product, '2.000');
        $this->setting($shop, 'checkout.payment_options', json_encode([
            ['code' => 'cash_on_delivery', 'label' => 'Cash on delivery', 'requires_proof' => false],
            [
                'code' => 'bank_transfer',
                'label' => 'Bank transfer',
                'requires_proof' => true,
                'instructions' => 'Transfer to the shop account.',
            ],
            [
                'code' => 'deposit_cod',
                'label' => '25% deposit',
                'requires_proof' => true,
                'instructions' => 'Transfer the deposit to the shop account.',
                'deposit_percentage' => '25',
            ],
        ], JSON_THROW_ON_ERROR), SettingType::Json);

        $response = $this->checkout($host, $user, $address, 'checkout-deposit-1', [
            'payment_method' => 'deposit_cod',
        ])->assertCreated()
            ->assertJsonPath('data.payment_options.0.cod_amount', '20000.00')
            ->assertJsonPath('data.payment_options.1.pay_now_amount', '20000.00')
            ->assertJsonPath('data.payment_options.2.pay_now_amount', '5000.00')
            ->assertJsonPath('data.payment_options.2.cod_amount', '15000.00');

        $orderId = $response->json('data.order.id');
        $this->assertDatabaseHas('payments', [
            'order_id' => $orderId,
            'method' => 'deposit_cod',
            'amount' => '5000.00',
            'requires_proof' => true,
        ]);
    }

    public function test_storefront_customer_can_manage_only_their_own_shop_addresses(): void
    {
        [$shop, $host] = $this->makeShop();
        [$user, $shopCustomer] = $this->makeCustomer($shop);
        $existingAddress = $this->makeAddress($shop, $shopCustomer);
        [, $otherShopCustomer] = $this->makeCustomer($shop);
        $otherAddress = $this->makeAddress($shop, $otherShopCustomer);
        $addressInput = [
            'label' => 'Office',
            'recipient_name' => 'Test Customer',
            'phone' => '09123456789',
            'address_line_1' => '99 Market Road',
            'city' => 'Yangon',
            'township' => 'Kamayut',
            'state' => 'Yangon',
            'country' => 'MM',
            'is_default' => true,
        ];
        $token = $user->createToken('checkout-addresses', ['api'])->plainTextToken;

        $created = $this->withToken($token)
            ->postJson("http://{$host}/api/v1/storefront/addresses", $addressInput)
            ->assertCreated()
            ->assertJsonPath('data.address.label', 'Office')
            ->assertJsonPath('data.address.is_default', true);
        $createdId = $created->json('data.address.id');

        $this->assertDatabaseHas('customer_addresses', [
            'id' => $createdId,
            'shop_id' => $shop->id,
            'shop_customer_id' => $shopCustomer->id,
        ]);
        $this->assertDatabaseHas('customer_addresses', [
            'id' => $existingAddress->id,
            'is_default' => false,
        ]);

        $this->withToken($token)
            ->putJson("http://{$host}/api/v1/storefront/addresses/{$createdId}", [
                ...$addressInput,
                'label' => 'Office updated',
                'is_default' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.address.label', 'Office updated');

        $this->withToken($token)
            ->putJson("http://{$host}/api/v1/storefront/addresses/{$otherAddress->id}", [
                ...$addressInput,
                'label' => 'Not yours',
            ])
            ->assertNotFound();
    }

    public function test_insufficient_stock_does_not_create_order_or_reserve_inventory(): void
    {
        [$shop, $host] = $this->makeShop();
        [$user, $shopCustomer] = $this->makeCustomer($shop);
        $address = $this->makeAddress($shop, $shopCustomer);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => true,
        ]);
        app(InventoryService::class)->recordChange(
            $product,
            null,
            InventoryTransactionType::OpeningStock,
            '1.000',
            'Initial stock',
        );
        $this->makeCart($shop, $shopCustomer, $product, '2.000');

        $this->checkout($host, $user, $address, 'checkout-no-stock')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cart']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('inventories', [
            'product_id' => $product->id,
            'quantity' => '1.000',
            'reserved_quantity' => '0.000',
        ]);
    }

    public function test_checkout_rejects_stale_cart_prices_and_client_supplied_totals(): void
    {
        [$shop, $host] = $this->makeShop();
        [$user, $shopCustomer] = $this->makeCustomer($shop);
        $address = $this->makeAddress($shop, $shopCustomer);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'selling_price' => '150.00',
            'track_inventory' => false,
        ]);
        $this->makeCart($shop, $shopCustomer, $product, '1.000', '100.00');

        $this->checkout($host, $user, $address, 'checkout-stale-price')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cart']);
        $this->assertDatabaseCount('orders', 0);

        $this->withToken($user->createToken('test', ['api'])->plainTextToken)
            ->postJson("http://{$host}/api/v1/storefront/checkout", [
                'customer_address_id' => $address->id,
                'payment_method' => 'cash_on_delivery',
                'subtotal' => '0.01',
                'discount' => '0.00',
                'shipping_fee' => '0.00',
                'total' => '0.01',
                'payment_status' => 'paid',
            ], ['Idempotency-Key' => 'checkout-client-total'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['subtotal', 'discount', 'shipping_fee', 'total', 'payment_status']);
    }

    public function test_invalid_discount_and_address_do_not_create_orders(): void
    {
        [$shop, $host] = $this->makeShop();
        [$user, $shopCustomer] = $this->makeCustomer($shop);
        $address = $this->makeAddress($shop, $shopCustomer);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $this->makeCart($shop, $shopCustomer, $product, '1.000');

        $this->checkout($host, $user, $address, 'checkout-invalid-discount', [
            'discount_code' => 'DOES-NOT-EXIST',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['discount_code']);

        $this->withToken($user->createToken('test', ['api'])->plainTextToken)
            ->postJson("http://{$host}/api/v1/storefront/checkout", [
                'customer_address_id' => 999999,
                'payment_method' => 'cash_on_delivery',
            ], ['Idempotency-Key' => 'checkout-invalid-address'])
            ->assertNotFound();

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_checkout_rejects_expired_exhausted_cross_shop_and_inapplicable_discounts(): void
    {
        [$shop, $host] = $this->makeShop();
        [$user, $shopCustomer] = $this->makeCustomer($shop);
        $address = $this->makeAddress($shop, $shopCustomer);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $targetProduct = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $this->makeCart($shop, $shopCustomer, $product, '1.000');

        Discount::query()->create([
            'shop_id' => $shop->id,
            'code' => 'EXPIRED',
            'type' => 'fixed',
            'value' => '1.00',
            'ends_at' => now()->subMinute(),
            'status' => 'active',
        ]);
        Discount::query()->create([
            'shop_id' => $shop->id,
            'code' => 'EXHAUSTED',
            'type' => 'fixed',
            'value' => '1.00',
            'usage_limit' => 1,
            'usage_count' => 1,
            'status' => 'active',
        ]);
        $targeted = Discount::query()->create([
            'shop_id' => $shop->id,
            'code' => 'TARGETED',
            'type' => 'fixed',
            'value' => '1.00',
            'status' => 'active',
        ]);
        $targeted->products()->attach($targetProduct->id, ['shop_id' => $shop->id]);
        $customerOnly = Discount::query()->create([
            'shop_id' => $shop->id,
            'code' => 'CUSTOMER-ONLY',
            'type' => 'fixed',
            'value' => '1.00',
            'status' => 'active',
        ]);
        $otherCustomer = Customer::query()->create();
        $shop->customerRelationships()->create([
            'customer_id' => $otherCustomer->id,
            'customer_code' => 'CUS-DISCOUNT-OTHER',
            'name' => 'Another customer',
            'status' => 'active',
        ]);
        $customerOnly->customers()->attach($otherCustomer->id, ['shop_id' => $shop->id]);
        [$otherShop] = $this->makeShop();
        Discount::query()->create([
            'shop_id' => $otherShop->id,
            'code' => 'OTHER-SHOP',
            'type' => 'fixed',
            'value' => '1.00',
            'status' => 'active',
        ]);

        foreach (['EXPIRED', 'EXHAUSTED', 'TARGETED', 'CUSTOMER-ONLY', 'OTHER-SHOP'] as $index => $code) {
            $this->checkout($host, $user, $address, 'checkout-ineligible-'.$index, [
                'discount_code' => $code,
            ])->assertUnprocessable()
                ->assertJsonValidationErrors(['discount_code']);
        }

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_customer_cannot_redeem_a_per_customer_coupon_twice(): void
    {
        [$shop, $host] = $this->makeShop();
        [$user, $shopCustomer] = $this->makeCustomer($shop);
        $address = $this->makeAddress($shop, $shopCustomer);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $this->makeCart($shop, $shopCustomer, $product, '1.000');
        Discount::query()->create([
            'shop_id' => $shop->id,
            'code' => 'ONE-USE',
            'type' => 'fixed',
            'value' => '1.00',
            'usage_limit' => 10,
            'per_customer_limit' => 1,
            'status' => 'active',
        ]);

        $this->checkout($host, $user, $address, 'checkout-first-use', [
            'discount_code' => 'ONE-USE',
        ])->assertCreated();

        $cart = Cart::query()
            ->where('shop_id', $shop->id)
            ->where('customer_id', $shopCustomer->customer_id)
            ->firstOrFail();
        $cart->items()->create([
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => '1.000',
            'unit_price' => $product->selling_price,
        ]);
        $this->checkout($host, $user, $address, 'checkout-second-use', [
            'discount_code' => 'ONE-USE',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['discount_code']);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('discounts', ['code' => 'ONE-USE', 'usage_count' => 1]);
    }

    public function test_idempotency_replays_the_same_order_and_rejects_key_reuse_with_different_input(): void
    {
        [$shop, $host] = $this->makeShop();
        [$user, $shopCustomer] = $this->makeCustomer($shop);
        $address = $this->makeAddress($shop, $shopCustomer);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $this->makeCart($shop, $shopCustomer, $product, '1.000');

        $first = $this->checkout($host, $user, $address, 'checkout-idempotent')
            ->assertCreated();
        $firstOrderId = $first->json('data.order.id');

        $this->checkout($host, $user, $address, 'checkout-idempotent')
            ->assertCreated()
            ->assertJsonPath('data.order.id', $firstOrderId);

        $this->checkout($host, $user, $address, 'checkout-idempotent', [
            'customer_note' => 'A different request payload',
        ])->assertConflict();

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('checkout_idempotencies', 1);
    }

    public function test_checkout_cannot_use_another_shops_cart_or_address(): void
    {
        [$shopA, $hostA] = $this->makeShop();
        [$shopB, $hostB] = $this->makeShop();
        [$user, $shopCustomerA] = $this->makeCustomer($shopA);
        $addressA = $this->makeAddress($shopA, $shopCustomerA);
        $productA = Product::factory()->active()->create([
            'shop_id' => $shopA->id,
            'track_inventory' => false,
        ]);
        $this->makeCart($shopA, $shopCustomerA, $productA, '1.000');
        $shopCustomerB = ShopCustomer::query()->create([
            'shop_id' => $shopB->id,
            'customer_id' => $shopCustomerA->customer_id,
            'customer_code' => 'CUS-CROSS-SHOP',
            'name' => $user->name,
            'phone' => $user->phone,
            'email' => $user->email,
            'status' => 'active',
            'total_orders' => 0,
            'total_spending' => '0.00',
        ]);
        $addressB = $this->makeAddress($shopB, $shopCustomerB);

        $this->checkout($hostB, $user, $addressB, 'checkout-cross-shop')
            ->assertNotFound();
        $this->assertDatabaseCount('orders', 0);

        $this->assertNotSame($hostA, $hostB);
        $this->assertDatabaseHas('carts', [
            'shop_id' => $shopA->id,
            'customer_id' => $shopCustomerA->customer_id,
        ]);
        $this->assertDatabaseMissing('carts', [
            'shop_id' => $shopB->id,
            'customer_id' => $shopCustomerA->customer_id,
        ]);
        $this->assertSame($shopA->id, $addressA->shop_id);
    }

    private function makeShop(): array
    {
        $shop = Shop::factory()->active()->create();
        $host = 'checkout-'.$shop->id.'.myanmarbiz.com';
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => $host,
            'type' => 'subdomain',
        ]);

        return [$shop, $host];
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

    private function makeAddress(Shop $shop, ShopCustomer $shopCustomer): CustomerAddress
    {
        return CustomerAddress::query()->create([
            'shop_id' => $shop->id,
            'shop_customer_id' => $shopCustomer->id,
            'recipient_name' => $shopCustomer->name,
            'phone' => $shopCustomer->phone,
            'address_line_1' => '12 Main Road',
            'city' => 'Yangon',
            'township' => 'Kamayut',
            'state' => 'Yangon',
            'country' => 'MM',
            'is_default' => true,
        ]);
    }

    private function makeCart(
        Shop $shop,
        ShopCustomer $shopCustomer,
        Product $product,
        string $quantity,
        ?string $price = null,
    ): Cart {
        $cart = Cart::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $shopCustomer->customer_id,
            'shop_customer_id' => $shopCustomer->id,
            'currency' => $shop->currency,
        ]);
        $cart->items()->create([
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => $price ?? $product->selling_price,
        ]);

        return $cart;
    }

    private function setting(Shop $shop, string $key, string $value, SettingType $type): void
    {
        ShopSetting::query()->create([
            'shop_id' => $shop->id,
            'key' => $key,
            'value' => $value,
            'type' => $type,
        ]);
    }

    private function checkout(
        string $host,
        User $user,
        CustomerAddress $address,
        string $key,
        array $extra = [],
    ): TestResponse {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('checkout-test', ['api'])->plainTextToken)
            ->postJson("http://{$host}/api/v1/storefront/checkout", [
                'customer_address_id' => $address->id,
                'payment_method' => 'cash_on_delivery',
                ...$extra,
            ], ['Idempotency-Key' => $key]);
    }
}
