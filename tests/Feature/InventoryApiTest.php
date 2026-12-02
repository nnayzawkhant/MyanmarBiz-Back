<?php

namespace Tests\Feature;

use App\Enums\InventoryTransactionType;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Inventory\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    public function test_shop_owner_can_adjust_stock_and_read_inventory_and_transaction_history(): void
    {
        [$shop, $owner, $token] = $this->makeShopOwner();
        $product = Product::factory()->create([
            'shop_id' => $shop->id,
            'barcode' => 'INV-PRODUCT-001',
        ]);

        $adjustment = $this->withToken($token)->postJson('/api/v1/shop/inventory/adjust', [
            'product_id' => $product->id,
            'type' => 'opening_stock',
            'quantity_change' => '5.250',
            'reorder_level' => '5.250',
            'reason' => 'Initial stock count',
            'reference_type' => 'stocktake',
            'reference_id' => 42,
        ])->assertCreated()
            ->assertJsonPath('data.transaction.type', 'opening_stock')
            ->assertJsonPath('data.transaction.quantity_before', '0.000')
            ->assertJsonPath('data.transaction.quantity_change', '5.250')
            ->assertJsonPath('data.transaction.quantity_after', '5.250')
            ->assertJsonPath('data.transaction.user.id', $owner->id);

        $inventoryId = Inventory::query()->value('id');
        $this->assertDatabaseHas('inventories', [
            'id' => $inventoryId,
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => '5.250',
            'reserved_quantity' => '0.000',
            'reorder_level' => '5.250',
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'id' => $adjustment->json('data.transaction.id'),
            'reference_type' => 'stocktake',
            'reference_id' => 42,
            'user_id' => $owner->id,
        ]);

        $this->withToken($token)->getJson('/api/v1/shop/inventory?stock_status=low_stock')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.available_quantity', '5.250')
            ->assertJsonPath('data.0.stock_status', 'low_stock')
            ->assertJsonPath('data.0.product.id', $product->id)
            ->assertJsonPath('data.0.product.barcode', 'INV-PRODUCT-001');

        $this->withToken($token)->getJson('/api/v1/shop/inventory?search=INV-PRODUCT-001')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.product.id', $product->id);

        $this->withToken($token)->getJson("/api/v1/shop/inventory/{$inventoryId}")
            ->assertOk()
            ->assertJsonPath('data.item.id', $inventoryId);

        $this->withToken($token)->getJson('/api/v1/shop/inventory/transactions?type=opening_stock')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.quantity_after', '5.250')
            ->assertJsonPath('data.0.product.name', $product->name)
            ->assertJsonPath('data.0.product.sku', $product->sku);
    }

    public function test_invalid_negative_stock_is_rejected_without_writing_a_transaction(): void
    {
        [$shop, , $token] = $this->makeShopOwner();
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        $this->addStock($product, '2.000');

        $this->withToken($token)->postJson('/api/v1/shop/inventory/adjust', [
            'product_id' => $product->id,
            'type' => 'sale',
            'quantity_change' => '-3.000',
            'reason' => 'Oversell attempt',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity_change']);

        $this->assertDatabaseCount('inventory_transactions', 1);
        $this->assertDatabaseHas('inventories', ['product_id' => $product->id, 'quantity' => '2.000']);
    }

    public function test_competing_sales_cannot_oversell_and_each_successful_change_is_atomic(): void
    {
        [$shop, , $token] = $this->makeShopOwner();
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        $this->addStock($product, '5.000');

        $this->withToken($token)->postJson('/api/v1/shop/inventory/adjust', [
            'product_id' => $product->id,
            'type' => 'sale',
            'quantity_change' => '-4.000',
            'reason' => 'First checkout',
        ])->assertCreated()
            ->assertJsonPath('data.transaction.quantity_after', '1.000');

        $this->withToken($token)->postJson('/api/v1/shop/inventory/adjust', [
            'product_id' => $product->id,
            'type' => 'sale',
            'quantity_change' => '-2.000',
            'reason' => 'Competing checkout',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('inventory_transactions', 2);
        $this->assertDatabaseHas('inventories', [
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => '1.000',
        ]);
    }

    public function test_backorders_allow_negative_available_stock_only_when_enabled(): void
    {
        [$shop, , $token] = $this->makeShopOwner();
        $product = Product::factory()->create([
            'shop_id' => $shop->id,
            'allow_backorder' => true,
        ]);

        $this->withToken($token)->postJson('/api/v1/shop/inventory/adjust', [
            'product_id' => $product->id,
            'type' => 'sale',
            'quantity_change' => '-2.000',
            'reason' => 'Backordered sale',
        ])->assertCreated()
            ->assertJsonPath('data.transaction.quantity_after', '-2.000');

        $this->assertDatabaseHas('inventories', [
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => '-2.000',
        ]);
    }

    public function test_inventory_and_history_are_isolated_by_tenant(): void
    {
        [$shopA, , $tokenA] = $this->makeShopOwner();
        [$shopB] = $this->makeShopOwner();
        $productA = Product::factory()->create(['shop_id' => $shopA->id]);
        $productB = Product::factory()->create(['shop_id' => $shopB->id]);
        $this->addStock($productB, '8.000');
        $inventoryB = Inventory::query()->where('shop_id', $shopB->id)->firstOrFail();

        $this->withToken($tokenA)->postJson('/api/v1/shop/inventory/adjust', [
            'product_id' => $productB->id,
            'type' => 'adjustment',
            'quantity_change' => '1.000',
            'reason' => 'Cross-shop attempt',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id']);
        $this->withToken($tokenA)->getJson("/api/v1/shop/inventory/{$inventoryB->id}")
            ->assertNotFound();
        $this->withToken($tokenA)->getJson('/api/v1/shop/inventory')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->withToken($tokenA)->getJson('/api/v1/shop/inventory/transactions')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->assertSame($shopA->id, $productA->shop_id);
        $this->assertDatabaseHas('inventories', [
            'shop_id' => $shopB->id,
            'product_id' => $productB->id,
            'quantity' => '8.000',
        ]);
    }

    public function test_variant_inventory_requires_a_variant_and_rejects_foreign_product_variant_pairs(): void
    {
        [$shop, , $token] = $this->makeShopOwner();
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        $otherProduct = Product::factory()->create(['shop_id' => $shop->id]);
        $variant = $otherProduct->variants()->create([
            'shop_id' => $shop->id,
            'sku' => 'INV-OTHER-VARIANT',
            'price' => '10.00',
        ]);

        $this->withToken($token)->postJson('/api/v1/shop/inventory/adjust', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'type' => 'opening_stock',
            'quantity_change' => '1.000',
            'reason' => 'Invalid variant',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['product_variant_id']);

        $productWithVariants = Product::factory()->create(['shop_id' => $shop->id]);
        $productWithVariants->variants()->create([
            'shop_id' => $shop->id,
            'sku' => 'INV-REQUIRED-VARIANT',
            'price' => '10.00',
        ]);
        $this->withToken($token)->postJson('/api/v1/shop/inventory/adjust', [
            'product_id' => $productWithVariants->id,
            'type' => 'opening_stock',
            'quantity_change' => '1.000',
            'reason' => 'Missing variant',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['product_variant_id']);
    }

    public function test_inventory_reservations_and_reserved_sales_use_the_shared_service_and_ledger(): void
    {
        [$shop] = $this->makeShopOwner();
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        $service = app(InventoryService::class);
        $service->recordChange(
            $product,
            null,
            InventoryTransactionType::OpeningStock,
            '5.000',
            'Initial inventory',
        );

        $service->reserve($product, null, '4.000', 'Online order reservation', 'order', 100);
        $inventory = Inventory::query()->firstOrFail();
        $this->assertSame('1.000', $inventory->available_quantity);

        try {
            $service->reserve($product, null, '2.000', 'Competing order reservation', 'order', 101);
            $this->fail('A reservation exceeding available stock should fail.');
        } catch (ValidationException) {
            $this->assertSame('4.000', $inventory->fresh()->reserved_quantity);
        }

        $service->consumeReserved($product, null, '4.000', 'Order completed', 'order', 100);
        $inventory->refresh();
        $this->assertSame('1.000', $inventory->quantity);
        $this->assertSame('0.000', $inventory->reserved_quantity);
        $this->assertSame('1.000', $inventory->available_quantity);
        $this->assertDatabaseHas('inventory_transactions', [
            'type' => 'sale',
            'quantity_change' => '-4.000',
            'reserved_quantity_change' => '-4.000',
            'reference_type' => 'order',
            'reference_id' => 100,
        ]);
    }

    public function test_stale_competing_service_calls_recheck_stock_before_committing(): void
    {
        [$shop] = $this->makeShopOwner();
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        $this->addStock($product, '5.000');
        $firstWorkerProduct = Product::query()->findOrFail($product->id);
        $secondWorkerProduct = Product::query()->findOrFail($product->id);
        $service = app(InventoryService::class);

        $service->recordChange(
            $firstWorkerProduct,
            null,
            InventoryTransactionType::Sale,
            '-4.000',
            'Concurrent checkout A',
        );

        try {
            $service->recordChange(
                $secondWorkerProduct,
                null,
                InventoryTransactionType::Sale,
                '-2.000',
                'Concurrent checkout B',
            );
            $this->fail('The stale second worker must see the committed stock balance.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('inventories', [
                'product_id' => $product->id,
                'quantity' => '1.000',
            ]);
        }

        $this->assertDatabaseCount('inventory_transactions', 2);
    }

    public function test_shop_members_without_adjust_permission_cannot_change_inventory(): void
    {
        [$shop, $owner] = $this->makeShopOwner();
        $staff = User::factory()->create();
        $shop->members()->create([
            'user_id' => $staff->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::create([
            'user_id' => $staff->id,
            'role_id' => Role::query()->where('slug', 'staff')->value('id'),
            'shop_id' => $shop->id,
        ]);
        $product = Product::factory()->create(['shop_id' => $shop->id]);

        $this->withToken($staff->createToken('test', ['api'])->plainTextToken)
            ->postJson('/api/v1/shop/inventory/adjust', [
                'product_id' => $product->id,
                'type' => 'opening_stock',
                'quantity_change' => '1.000',
                'reason' => 'Unauthorized',
            ])->assertForbidden();

        $this->assertDatabaseCount('inventory_transactions', 0);
        $this->assertNotSame($owner->id, $staff->id);
    }

    private function makeShopOwner(): array
    {
        $owner = User::factory()->create();
        $shop = Shop::factory()->active()->create(['owner_id' => $owner->id]);
        $shop->members()->create([
            'user_id' => $owner->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::create([
            'user_id' => $owner->id,
            'role_id' => Role::query()->where('slug', 'shop-owner')->value('id'),
            'shop_id' => $shop->id,
        ]);

        return [$shop, $owner, $owner->createToken('test', ['api'])->plainTextToken];
    }

    private function addStock(Product $product, string $quantity): void
    {
        app(InventoryService::class)->recordChange(
            $product,
            null,
            InventoryTransactionType::OpeningStock,
            $quantity,
            'Test opening stock',
        );
    }
}
