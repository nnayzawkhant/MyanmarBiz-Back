<?php

namespace Tests\Feature;

use App\Enums\InventoryTransactionType;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\PosSession;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\ShopDomain;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class PosApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenancy.platform_domain' => 'myanmarbiz.com',
            'tenancy.allow_localhost_single_shop' => false,
        ]);
        $this->seed();
    }

    public function test_cashier_can_record_server_priced_sale_with_discount_and_receipt(): void
    {
        [$shop, $host, $owner, $ownerToken] = $this->makeShopOwnerWithToken();
        [$cashier, $token] = $this->makeMember($shop, 'cashier');
        $session = $this->openSession($host, $token, '100.00');
        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/pos/sessions/current")
            ->assertOk()
            ->assertJsonPath('data.session.id', $session->json('data.session.id'));
        $product = $this->product($shop, '1000.00');
        $product->update(['barcode' => 'POS-PRODUCT-1001']);
        $this->addStock($product, '10.000');
        Discount::query()->create([
            'shop_id' => $shop->id,
            'code' => 'POS10',
            'type' => 'percentage',
            'value' => '10.00',
            'minimum_subtotal' => '0.00',
            'usage_count' => 0,
            'status' => 'active',
        ]);

        $sale = $this->postSale($host, $token, [
            'items' => [['product_id' => $product->id, 'quantity' => '2.000']],
            'payment_method' => 'cash',
            'amount_received' => '5000.00',
            'discount_code' => 'pos10',
            'customer_name' => 'Walk-in buyer',
        ], 'pos-sale-001')->assertCreated()
            ->assertJsonPath('data.sale.status', 'completed')
            ->assertJsonPath('data.sale.customer.name', 'Walk-in buyer')
            ->assertJsonPath('data.sale.subtotal', '2000.00')
            ->assertJsonPath('data.sale.discount_total', '200.00')
            ->assertJsonPath('data.sale.total', '1800.00')
            ->assertJsonPath('data.sale.items.0.unit_price', '1000.00')
            ->assertJsonPath('data.sale.items.0.sku', $product->sku)
            ->assertJsonPath('data.sale.items.0.barcode', 'POS-PRODUCT-1001')
            ->assertJsonPath('data.sale.payments.0.method', 'cash')
            ->assertJsonPath('data.sale.payments.0.amount', '1800.00')
            ->assertJsonPath('data.sale.payments.0.amount_received', '5000.00')
            ->assertJsonPath('data.sale.payments.0.change_amount', '3200.00');

        $saleId = $sale->json('data.sale.id');
        $this->assertDatabaseHas('pos_sales', [
            'id' => $saleId,
            'shop_id' => $shop->id,
            'pos_session_id' => $session->json('data.session.id'),
            'cashier_id' => $cashier->id,
            'receipt_number' => $sale->json('data.sale.receipt_number'),
        ]);
        $this->assertDatabaseHas('pos_sale_items', [
            'pos_sale_id' => $saleId,
            'cost_price' => '10.00',
        ]);
        $this->assertDatabaseHas('inventories', [
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => '8.000',
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'type' => 'sale',
            'reference_type' => 'pos_sale',
            'reference_id' => $saleId,
            'quantity_change' => '-2.000',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'shop_id' => $shop->id,
            'action' => 'pos.sale_created',
            'entity_id' => $saleId,
            'user_id' => $cashier->id,
        ]);
        $this->assertDatabaseHas('discounts', ['code' => 'POS10', 'usage_count' => 1]);
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/pos/sales")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.receipt_number', $sale->json('data.sale.receipt_number'));
        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/pos/sales/{$saleId}")
            ->assertOk()
            ->assertJsonPath('data.sale.id', $saleId);
        $this->assertNotSame($owner->id, $cashier->id);
    }

    public function test_insufficient_stock_rolls_back_sale_payment_and_inventory_history(): void
    {
        [$shop, $host, , $token] = $this->makeShopOwnerWithToken();
        $this->openSession($host, $token, '0.00');
        $product = $this->product($shop, '10.00');
        $this->addStock($product, '1.000');

        $this->postSale($host, $token, [
            'items' => [['product_id' => $product->id, 'quantity' => '2.000']],
            'payment_method' => 'cash',
        ], 'pos-no-stock')->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.quantity']);

        $this->assertDatabaseCount('pos_sales', 0);
        $this->assertDatabaseCount('pos_payments', 0);
        $this->assertDatabaseCount('inventory_transactions', 1);
        $this->assertDatabaseHas('inventories', ['product_id' => $product->id, 'quantity' => '1.000']);
    }

    public function test_cash_sale_rejects_an_amount_received_below_the_total(): void
    {
        [$shop, $host, , $token] = $this->makeShopOwnerWithToken();
        $this->openSession($host, $token, '0.00');
        $product = $this->product($shop, '3500.00');
        $this->addStock($product, '2.000');

        $this->postSale($host, $token, [
            'items' => [['product_id' => $product->id, 'quantity' => '1.000']],
            'payment_method' => 'cash',
            'amount_received' => '3000.00',
        ], 'pos-short-cash')->assertUnprocessable()
            ->assertJsonValidationErrors(['amount_received']);

        $this->assertDatabaseCount('pos_sales', 0);
        $this->assertDatabaseCount('pos_payments', 0);
    }

    public function test_non_cash_sale_requires_exact_payment_to_keep_change_accounting_consistent(): void
    {
        [$shop, $host, , $token] = $this->makeShopOwnerWithToken();
        $this->openSession($host, $token, '0.00');
        $product = $this->product($shop, '3500.00');
        $this->addStock($product, '2.000');

        $this->postSale($host, $token, [
            'items' => [['product_id' => $product->id, 'quantity' => '1.000']],
            'payment_method' => 'kbzpay',
            'amount_received' => '5000.00',
        ], 'pos-noncash-overpay')->assertUnprocessable()
            ->assertJsonValidationErrors(['amount_received']);

        $this->assertDatabaseCount('pos_sales', 0);
        $this->assertDatabaseCount('pos_payments', 0);
    }

    public function test_refund_returns_stock_and_cannot_be_applied_twice(): void
    {
        [$shop, $host, , $token] = $this->makeShopOwnerWithToken();
        $this->openSession($host, $token, '0.00');
        $product = $this->product($shop, '25.00');
        $this->addStock($product, '5.000');
        $saleResponse = $this->postSale($host, $token, [
            'items' => [['product_id' => $product->id, 'quantity' => '2.000']],
            'payment_method' => 'wavepay',
            'payment_reference' => 'WAVE-2033',
        ], 'pos-refund-sale')->assertCreated();
        $saleId = $saleResponse->json('data.sale.id');

        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/pos/sales/{$saleId}/refund", [
            'reason' => 'Customer returned the items.',
        ])->assertOk()
            ->assertJsonPath('data.sale.status', 'refunded')
            ->assertJsonPath('data.sale.payments.1.kind', 'refund')
            ->assertJsonPath('data.sale.payments.1.method', 'wavepay')
            ->assertJsonPath('data.sale.payments.1.amount', '50.00');

        $this->assertDatabaseHas('inventories', ['product_id' => $product->id, 'quantity' => '5.000']);
        $this->assertDatabaseHas('inventory_transactions', [
            'type' => 'return',
            'reference_type' => 'pos_sale',
            'reference_id' => $saleId,
            'quantity_change' => '2.000',
        ]);
        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/pos/sales/{$saleId}/refund", [
            'reason' => 'Duplicate attempt.',
        ])->assertUnprocessable();
        $this->assertDatabaseCount('pos_sales', 1);
        $this->assertDatabaseCount('pos_payments', 2);
    }

    public function test_idempotent_sale_replays_and_conflicting_reuse_is_rejected(): void
    {
        [$shop, $host, , $token] = $this->makeShopOwnerWithToken();
        $this->openSession($host, $token, '0.00');
        $product = $this->product($shop, '5.00');
        $this->addStock($product, '10.000');
        $payload = [
            'items' => [['product_id' => $product->id, 'quantity' => '1.000']],
            'payment_method' => 'cash',
        ];

        $first = $this->postSale($host, $token, $payload, 'pos-idempotency-key')->assertCreated();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $replay = $this->postSale($host, $token, $payload, 'pos-idempotency-key')->assertCreated();
        $this->assertSame($first->json('data.sale.id'), $replay->json('data.sale.id'));
        $this->postSale($host, $token, [
            ...$payload,
            'payment_method' => 'bank',
        ], 'pos-idempotency-key')->assertStatus(409);

        $this->assertDatabaseCount('pos_sales', 1);
        $this->assertDatabaseCount('pos_payments', 1);
        $this->assertDatabaseHas('inventories', ['product_id' => $product->id, 'quantity' => '9.000']);
    }

    public function test_registered_customer_and_variant_sale_use_shop_scope_and_variant_price(): void
    {
        [$shop, $host, , $token] = $this->makeShopOwnerWithToken();
        $this->openSession($host, $token, '0.00');
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'selling_price' => '999.00',
            'track_inventory' => false,
        ]);
        $variant = ProductVariant::query()->create([
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'sku' => 'POS-VARIANT-1',
            'barcode' => 'POS-VARIANT-1001',
            'price' => '25.50',
            'cost_price' => '10.00',
            'track_inventory' => true,
            'allow_backorder' => false,
            'attributes' => ['Size' => 'M', 'Color' => 'Black'],
            'status' => 'active',
        ]);
        $this->addVariantStock($product, $variant, '4.000');
        $customer = Customer::query()->create();
        $shopCustomer = ShopCustomer::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $customer->id,
            'customer_code' => 'POS-CUS-001',
            'name' => 'Registered Customer',
            'phone' => '09123456789',
            'status' => 'active',
        ]);

        $response = $this->postSale($host, $token, [
            'items' => [[
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'quantity' => '2.000',
            ]],
            'payment_method' => 'bank',
            'customer_id' => $customer->id,
            'customer_name' => 'Untrusted Client Name',
        ], 'pos-registered-variant')->assertCreated()
            ->assertJsonPath('data.sale.customer.id', $customer->id)
            ->assertJsonPath('data.sale.customer.name', 'Registered Customer')
            ->assertJsonPath('data.sale.items.0.sku', 'POS-VARIANT-1')
            ->assertJsonPath('data.sale.items.0.barcode', 'POS-VARIANT-1001')
            ->assertJsonPath('data.sale.items.0.variant.Size', 'M')
            ->assertJsonPath('data.sale.items.0.unit_price', '25.50')
            ->assertJsonPath('data.sale.total', '51.00');

        $this->assertDatabaseHas('pos_sales', [
            'id' => $response->json('data.sale.id'),
            'shop_customer_id' => $shopCustomer->id,
            'customer_id' => $customer->id,
            'customer_name' => 'Registered Customer',
        ]);
        $this->assertDatabaseHas('inventories', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'quantity' => '2.000',
        ]);
    }

    public function test_session_close_calculates_cash_and_other_payment_summary(): void
    {
        [$shop, $host, , $ownerToken] = $this->makeShopOwnerWithToken();
        $this->openSession($host, $ownerToken, '1000.00');
        $cashier = $this->makeMember($shop, 'cashier');
        $cashierToken = $cashier[1];
        $cashierSession = $this->openSession($host, $cashierToken, '50.00');
        $product = $this->product($shop, '500.00');
        $this->addStock($product, '5.000');
        $this->postSale($host, $cashierToken, [
            'items' => [['product_id' => $product->id, 'quantity' => '1.000']],
            'payment_method' => 'cash',
            'amount_received' => '1000.00',
        ], 'pos-close-cash')->assertCreated()
            ->assertJsonPath('data.sale.payments.0.amount', '500.00')
            ->assertJsonPath('data.sale.payments.0.amount_received', '1000.00')
            ->assertJsonPath('data.sale.payments.0.change_amount', '500.00');
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->postSale($host, $cashierToken, [
            'items' => [['product_id' => $product->id, 'quantity' => '1.000']],
            'payment_method' => 'kbzpay',
        ], 'pos-close-kbz')->assertCreated();

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->postJson(
            "http://{$host}/api/v1/shop/pos/sessions/{$cashierSession->json('data.session.id')}/close",
            ['actual_cash' => '600.00'],
        )->assertOk()
            ->assertJsonPath('data.session.status', 'closed')
            ->assertJsonPath('data.session.closing_summary.opening_cash', '50.00')
            ->assertJsonPath('data.session.closing_summary.cash_sales', '500.00')
            ->assertJsonPath('data.session.closing_summary.other_payments', '500.00')
            ->assertJsonPath('data.session.closing_summary.refunds', '0.00')
            ->assertJsonPath('data.session.closing_summary.expected_cash', '550.00')
            ->assertJsonPath('data.session.closing_summary.actual_cash', '600.00')
            ->assertJsonPath('data.session.closing_summary.difference', '50.00');
        $this->assertDatabaseHas('pos_sessions', [
            'id' => $cashierSession->json('data.session.id'),
            'shop_id' => $shop->id,
            'status' => 'closed',
        ]);
    }

    public function test_cashier_can_record_idempotent_cash_movements_and_reconcile_them_when_closing(): void
    {
        [$shop, $host, , $token] = $this->makeShopOwnerWithToken();
        $session = $this->openSession($host, $token, '100.00');
        $sessionId = $session->json('data.session.id');
        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/pos/sessions?status=open")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $sessionId)
            ->assertJsonPath('data.0.status', 'open');
        $cashInPayload = [
            'direction' => 'cash_in',
            'amount' => '50.00',
            'reason' => 'Add change float.',
        ];

        $cashIn = $this->withToken($token)->postJson(
            "http://{$host}/api/v1/shop/pos/sessions/{$sessionId}/cash-movements",
            $cashInPayload,
            ['Idempotency-Key' => 'pos-cash-in-001'],
        )->assertCreated()
            ->assertJsonPath('data.movement.direction', 'cash_in')
            ->assertJsonPath('data.movement.amount', '50.00')
            ->assertJsonPath('data.movement.recorder.id', $shop->owner_id);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $replay = $this->withToken($token)->postJson(
            "http://{$host}/api/v1/shop/pos/sessions/{$sessionId}/cash-movements",
            $cashInPayload,
            ['Idempotency-Key' => 'pos-cash-in-001'],
        )->assertCreated();
        $this->assertSame($cashIn->json('data.movement.id'), $replay->json('data.movement.id'));

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson(
            "http://{$host}/api/v1/shop/pos/sessions/{$sessionId}/cash-movements",
            ['direction' => 'cash_out', 'amount' => '10.00', 'reason' => 'Different request.'],
            ['Idempotency-Key' => 'pos-cash-in-001'],
        )->assertStatus(409);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson(
            "http://{$host}/api/v1/shop/pos/sessions/{$sessionId}/cash-movements",
            ['direction' => 'cash_out', 'amount' => '10.00', 'reason' => 'Petty cash.'],
            ['Idempotency-Key' => 'pos-cash-out-001'],
        )->assertCreated();

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/pos/sessions/{$sessionId}/cash-movements")
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.direction', 'cash_out')
            ->assertJsonPath('data.1.direction', 'cash_in');

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson(
            "http://{$host}/api/v1/shop/pos/sessions/{$sessionId}/close",
            ['actual_cash' => '140.00'],
        )->assertOk()
            ->assertJsonPath('data.session.closing_summary.cash_in', '50.00')
            ->assertJsonPath('data.session.closing_summary.cash_out', '10.00')
            ->assertJsonPath('data.session.closing_summary.expected_cash', '140.00')
            ->assertJsonPath('data.session.closing_summary.difference', '0.00');

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/pos/sessions?status=closed")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.closing_summary.cash_in', '50.00')
            ->assertJsonPath('data.0.closing_summary.cash_out', '10.00');

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/pos/sessions/{$sessionId}/cash-movements")
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson(
            "http://{$host}/api/v1/shop/pos/sessions/{$sessionId}/cash-movements",
            ['direction' => 'cash_in', 'amount' => '5.00', 'reason' => 'Late adjustment.'],
            ['Idempotency-Key' => 'pos-cash-after-close'],
        )->assertUnprocessable()
            ->assertJsonValidationErrors(['session']);

        $this->assertDatabaseCount('pos_cash_movements', 2);
        $this->assertDatabaseHas('pos_sessions', [
            'id' => $sessionId,
            'shop_id' => $shop->id,
            'cash_in' => '50.00',
            'cash_out' => '10.00',
            'expected_cash' => '140.00',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'shop_id' => $shop->id,
            'action' => 'pos.cash_movement_recorded',
            'user_id' => $shop->owner_id,
        ]);
    }

    public function test_cash_movement_api_validates_inputs_and_hides_other_shops_sessions(): void
    {
        [, $hostA, , $tokenA] = $this->makeShopOwnerWithToken();
        [$shopB, , $ownerB] = $this->makeShopOwnerWithToken();
        $sessionA = $this->openSession($hostA, $tokenA, '0.00');
        $sessionB = PosSession::factory()->create([
            'shop_id' => $shopB->id,
            'user_id' => $ownerB->id,
        ]);
        $sessionAId = $sessionA->json('data.session.id');

        $this->withToken($tokenA)->postJson(
            "http://{$hostA}/api/v1/shop/pos/sessions/{$sessionAId}/cash-movements",
            ['direction' => 'transfer', 'amount' => '0.00', 'reason' => ''],
            ['Idempotency-Key' => 'invalid-cash-movement'],
        )->assertUnprocessable()
            ->assertJsonValidationErrors(['direction', 'amount', 'reason']);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)->postJson(
            "http://{$hostA}/api/v1/shop/pos/sessions/{$sessionAId}/cash-movements",
            ['direction' => 'cash_in', 'amount' => '5.00', 'reason' => 'Change float.'],
        )->assertUnprocessable()
            ->assertJsonValidationErrors(['Idempotency-Key']);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)->getJson("http://{$hostA}/api/v1/shop/pos/sessions/{$sessionB->id}/cash-movements")
            ->assertNotFound();

        $this->assertDatabaseCount('pos_cash_movements', 0);
    }

    public function test_cashier_permissions_and_cross_shop_sale_isolation_are_enforced(): void
    {
        [$shopA, $hostA, , $ownerTokenA] = $this->makeShopOwnerWithToken();
        [$shopB, $hostB, $ownerB, $ownerTokenB] = $this->makeShopOwnerWithToken();
        [$cashier, $cashierToken] = $this->makeMember($shopA, 'cashier');
        [, $staffToken] = $this->makeMember($shopA, 'staff');
        $this->assertTrue($ownerB->hasPermission('pos.create', $shopB));
        $this->assertTrue(app(AuthorizationService::class)->isShopMember($ownerB, $shopB));
        $this->assertTrue($cashier->hasPermission('pos.view', $shopA));
        $this->assertTrue(app(AuthorizationService::class)->isShopMember($cashier, $shopA));
        $this->assertTrue(Gate::forUser($cashier)->allows('pos.view', $shopA));

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->openSession($hostB, $ownerTokenB, '0.00');
        $productB = $this->product($shopB, '5.00');
        $this->addStock($productB, '2.000');
        $saleB = $this->postSale($hostB, $ownerTokenB, [
            'items' => [['product_id' => $productB->id, 'quantity' => '1.000']],
            'payment_method' => 'cash',
        ], 'pos-cross-shop')->assertCreated();
        $saleId = $saleB->json('data.sale.id');

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($cashierToken)->getJson("http://{$hostA}/api/v1/shop/pos/sales/{$saleId}")
            ->assertNotFound();
        $this->withToken($cashierToken)->postJson("http://{$hostA}/api/v1/shop/pos/sales/{$saleId}/refund", [
            'reason' => 'Cross-shop attempt.',
        ])->assertNotFound();
        $this->assertDatabaseHas('pos_sales', ['id' => $saleId, 'shop_id' => $shopB->id, 'status' => 'completed']);
        $this->assertNotSame($shopA->id, $shopB->id);
        $this->assertNotSame($ownerTokenA, $ownerTokenB);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($staffToken)->postJson("http://{$hostA}/api/v1/shop/pos/sessions/open", [
            'opening_cash' => '0.00',
        ])->assertForbidden();
    }

    private function makeShopOwnerWithToken(): array
    {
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
        $businessPlan = SubscriptionPlan::query()->where('slug', 'business')->firstOrFail();
        $shop->subscriptions()->create([
            'subscription_plan_id' => $businessPlan->id,
            'status' => 'active',
            'starts_at' => now(),
        ]);
        $host = 'pos-'.$shop->id.'.myanmarbiz.com';
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => $host,
            'type' => 'subdomain',
        ]);

        return [$shop, $host, $owner, $owner->createToken('pos-owner', ['api'])->plainTextToken];
    }

    private function makeMember(Shop $shop, string $roleSlug): array
    {
        $user = User::factory()->create();
        $shop->members()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => Role::query()->where('slug', $roleSlug)->value('id'),
            'shop_id' => $shop->id,
        ]);

        return [$user, $user->createToken('pos-'.$roleSlug, ['api'])->plainTextToken];
    }

    private function openSession(string $host, string $token, string $openingCash)
    {
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->postJson("http://{$host}/api/v1/shop/pos/sessions/open", [
            'opening_cash' => $openingCash,
        ])->assertCreated();
    }

    private function postSale(string $host, string $token, array $payload, string $key)
    {
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->postJson("http://{$host}/api/v1/shop/pos/sales", $payload, [
            'Idempotency-Key' => $key,
        ]);
    }

    private function product(Shop $shop, string $price): Product
    {
        return Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'selling_price' => $price,
            'track_inventory' => true,
        ]);
    }

    private function addStock(Product $product, string $quantity): void
    {
        app(InventoryService::class)->recordChange(
            $product,
            null,
            InventoryTransactionType::OpeningStock,
            $quantity,
            'POS test initial stock',
        );
    }

    private function addVariantStock(Product $product, ProductVariant $variant, string $quantity): void
    {
        app(InventoryService::class)->recordChange(
            $product,
            $variant,
            InventoryTransactionType::OpeningStock,
            $quantity,
            'POS test initial variant stock',
        );
    }
}
