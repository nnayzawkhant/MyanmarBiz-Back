<?php

namespace Tests\Feature;

use App\Enums\InventoryTransactionType;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Inventory\InventoryService;
use App\Services\Product\ProductVariantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductVariantApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    public function test_shop_owner_can_create_read_update_and_delete_variants_with_options(): void
    {
        [$shop, $token] = $this->makeShopOwner();
        $product = Product::factory()->create([
            'shop_id' => $shop->id,
            'sku' => 'TEE-BASE',
            'selling_price' => '10000.00',
        ]);

        $created = $this->withToken($token)->postJson("/api/v1/shop/products/{$product->id}/variants", [
            'sku' => 'TEE-M-BLACK',
            'barcode' => '111222333',
            'price' => '15000.00',
            'cost_price' => '8000.00',
            'weight' => '0.250',
            'status' => 'active',
            'options' => ['Size' => 'M', 'Color' => 'Black'],
        ])->assertCreated()
            ->assertJsonPath('data.variant.price', '15000.00')
            ->assertJsonPath('data.variant.status', 'active')
            ->assertJsonPath('data.variant.options.Size', 'M')
            ->assertJsonPath('data.variant.options.Color', 'Black');
        $variantId = $created->json('data.variant.id');
        $this->withToken($token)->postJson('/api/v1/shop/inventory/adjust', [
            'product_id' => $product->id,
            'product_variant_id' => $variantId,
            'type' => 'opening_stock',
            'quantity_change' => '5.000',
            'reason' => 'Initial stock',
        ])->assertCreated();
        $this->assertDatabaseHas('product_variants', [
            'id' => $variantId,
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'sku' => 'TEE-M-BLACK',
            'price' => '15000.00',
        ]);
        $this->assertDatabaseHas('inventories', [
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'product_variant_id' => $variantId,
            'quantity' => '5.000',
        ]);

        $this->withToken($token)->getJson("/api/v1/shop/products/{$product->id}/variants")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $variantId);
        $this->withToken($token)->getJson("/api/v1/shop/products/{$product->id}/variants?sort=-available_quantity")
            ->assertOk()
            ->assertJsonPath('data.0.available_quantity', '5.000');

        $this->withToken($token)->putJson("/api/v1/shop/products/{$product->id}/variants/{$variantId}", [
            'price' => '16000.00',
            'options' => ['Size' => 'L', 'Color' => 'White'],
        ])->assertOk()
            ->assertJsonPath('data.variant.price', '16000.00')
            ->assertJsonPath('data.variant.options.Size', 'L')
            ->assertJsonPath('data.variant.options.Color', 'White');

        $this->withToken($token)->deleteJson("/api/v1/shop/products/{$product->id}/variants/{$variantId}")
            ->assertOk();
        $this->assertSoftDeleted('product_variants', ['id' => $variantId]);
    }

    public function test_variant_sku_is_unique_within_shop_and_cannot_conflict_with_product_sku(): void
    {
        [$shop, $token] = $this->makeShopOwner();
        $product = Product::factory()->create(['shop_id' => $shop->id, 'sku' => 'BASE-SKU']);
        $otherProduct = Product::factory()->create(['shop_id' => $shop->id]);
        $variant = $this->createVariant($product, 'VARIANT-001');

        $this->withToken($token)->postJson("/api/v1/shop/products/{$otherProduct->id}/variants", [
            'sku' => $variant->sku,
            'price' => '100.00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['sku']);

        $this->withToken($token)->postJson("/api/v1/shop/products/{$otherProduct->id}/variants", [
            'sku' => 'BASE-SKU',
            'price' => '100.00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['sku']);

        $this->assertSame(1, ProductVariant::where('shop_id', $shop->id)->count());
    }

    public function test_cross_shop_products_and_nested_variant_ids_are_not_accessible(): void
    {
        [$shopA, $tokenA] = $this->makeShopOwner();
        [$shopB] = $this->makeShopOwner();
        $productA = Product::factory()->create(['shop_id' => $shopA->id]);
        $productB = Product::factory()->create(['shop_id' => $shopB->id]);
        $variantB = $this->createVariant($productB, 'OTHER-SHOP-001');

        $this->withToken($tokenA)->getJson("/api/v1/shop/products/{$productB->id}/variants")
            ->assertNotFound();
        $this->withToken($tokenA)->postJson("/api/v1/shop/products/{$productB->id}/variants", [
            'sku' => 'CROSS-SHOP',
            'price' => '200.00',
        ])->assertNotFound();
        $this->withToken($tokenA)->putJson("/api/v1/shop/products/{$productA->id}/variants/{$variantB->id}", [
            'price' => '1.00',
        ])->assertNotFound();
        $this->withToken($tokenA)->deleteJson("/api/v1/shop/products/{$productA->id}/variants/{$variantB->id}")
            ->assertNotFound();
    }

    public function test_storefront_returns_database_variant_prices_and_product_price_for_standalone_items(): void
    {
        $shop = Shop::factory()->active()->create();
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'variants-storefront-example.com',
        ]);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'sku' => 'TSHIRT-BASE',
            'selling_price' => '10000.00',
            'slug' => 'cotton-tshirt',
        ]);
        $this->createVariant($product, 'TSHIRT-S', [
            'price' => '15000.00',
            'stock_quantity' => 2,
            'options' => ['Size' => 'S', 'Color' => 'Black'],
        ]);
        $this->createVariant($product, 'TSHIRT-M', [
            'price' => '18000.00',
            'stock_quantity' => 0,
            'options' => ['Size' => 'M', 'Color' => 'Black'],
        ]);
        $standalone = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'sku' => 'MUG-001',
            'selling_price' => '5000.00',
            'slug' => 'coffee-mug',
        ]);
        app(InventoryService::class)->recordChange(
            $standalone,
            null,
            InventoryTransactionType::OpeningStock,
            '1.000',
            'Initial storefront stock',
        );

        $this->getJson("http://{$domain->domain}/api/v1/storefront/products?min_price=14000")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.slug', 'cotton-tshirt')
            ->assertJsonPath('data.0.purchasable_price', '15000.00')
            ->assertJsonPath('data.0.variants.0.price', '15000.00')
            ->assertJsonPath('data.0.variants.0.options.Size', 'S')
            ->assertJsonMissing(['sku' => 'TSHIRT-S']);

        $this->getJson("http://{$domain->domain}/api/v1/storefront/products/coffee-mug")
            ->assertOk()
            ->assertJsonPath('data.product.id', $standalone->id)
            ->assertJsonPath('data.product.purchasable_price', '5000.00')
            ->assertJsonPath('data.product.variants', []);
    }

    public function test_variant_price_and_options_are_validated(): void
    {
        [$shop, $token] = $this->makeShopOwner();
        $product = Product::factory()->create(['shop_id' => $shop->id]);

        $this->withToken($token)->postJson("/api/v1/shop/products/{$product->id}/variants", [
            'sku' => 'BAD-VARIANT',
            'price' => '1.234',
            'options' => ['Size' => ''],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['price', 'options.Size']);
    }

    public function test_variant_stock_cannot_be_changed_outside_inventory_transactions(): void
    {
        [$shop, $token] = $this->makeShopOwner();
        $product = Product::factory()->create(['shop_id' => $shop->id]);

        $this->withToken($token)->postJson("/api/v1/shop/products/{$product->id}/variants", [
            'sku' => 'NO-DIRECT-STOCK',
            'price' => '50.00',
            'stock_quantity' => 3,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['stock_quantity']);

        $this->assertDatabaseCount('product_variants', 0);
        $this->assertDatabaseCount('inventory_transactions', 0);
    }

    public function test_duplicate_option_combinations_are_rejected(): void
    {
        [$shop, $token] = $this->makeShopOwner();
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        $this->createVariant($product, 'OPTION-001', [
            'options' => ['Size' => 'M', 'Color' => 'Black'],
        ]);

        $this->withToken($token)->postJson("/api/v1/shop/products/{$product->id}/variants", [
            'sku' => 'OPTION-002',
            'price' => '100.00',
            'options' => ['Color' => 'black', 'Size' => 'm'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['options']);
    }

    public function test_backend_resolves_variant_price_and_never_falls_back_after_variants_exist(): void
    {
        $shop = Shop::factory()->active()->create();
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'sku' => 'PRICE-BASE',
            'selling_price' => '500.00',
        ]);
        $variant = $this->createVariant($product, 'PRICE-VARIANT', ['price' => '750.25']);
        $service = app(ProductVariantService::class);

        $this->assertSame('750.25', $service->resolvePurchasablePrice($product, $variant->id));
        $this->assertSame('500.00', $service->resolvePurchasablePrice(
            Product::factory()->active()->create([
                'shop_id' => $shop->id,
                'sku' => 'PRICE-STANDALONE',
                'selling_price' => '500.00',
            ]),
        ));

        $this->expectException(ValidationException::class);
        $service->resolvePurchasablePrice($product);
    }

    public function test_soft_deleting_every_variant_does_not_make_variant_product_sellable_at_parent_price(): void
    {
        $shop = Shop::factory()->active()->create();
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'deleted-variants-example.com',
        ]);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'sku' => 'DELETED-BASE',
            'slug' => 'deleted-variant-product',
            'selling_price' => '1.00',
        ]);
        $variant = $this->createVariant($product, 'DELETED-VARIANT', ['price' => '100.00']);
        $variant->delete();

        $this->getJson("http://{$domain->domain}/api/v1/storefront/products/deleted-variant-product")
            ->assertNotFound();
    }

    public function test_parent_backorder_setting_does_not_make_unavailable_variants_purchasable(): void
    {
        $shop = Shop::factory()->active()->create();
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'unavailable-variant-example.com',
        ]);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'sku' => 'UNAVAILABLE-BASE',
            'slug' => 'unavailable-variants',
            'allow_backorder' => true,
        ]);
        $this->createVariant($product, 'UNAVAILABLE-VARIANT', ['stock_quantity' => 0]);

        $this->getJson("http://{$domain->domain}/api/v1/storefront/products/unavailable-variants")
            ->assertNotFound();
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
        $role = Role::where('slug', 'shop-owner')->firstOrFail();
        UserRole::create([
            'user_id' => $owner->id,
            'role_id' => $role->id,
            'shop_id' => $shop->id,
        ]);

        return [$shop, $owner->createToken('test', ['api'])->plainTextToken];
    }

    private function createVariant(Product $product, string $sku, array $attributes = []): ProductVariant
    {
        $options = $attributes['options'] ?? [];
        $stockQuantity = $attributes['stock_quantity'] ?? 10;
        unset($attributes['options']);
        unset($attributes['stock_quantity']);

        $variant = $product->variants()->create([
            'shop_id' => $product->shop_id,
            'sku' => $sku,
            'price' => $attributes['price'] ?? '100.00',
            'cost_price' => '50.00',
            'track_inventory' => true,
            'allow_backorder' => false,
            'status' => 'active',
            ...$attributes,
        ]);
        if ($stockQuantity > 0) {
            app(InventoryService::class)->recordChange(
                $product,
                $variant,
                InventoryTransactionType::OpeningStock,
                (string) $stockQuantity,
                'Initial variant stock',
            );
        }

        foreach ($options as $name => $value) {
            $option = $product->variantOptions()->firstOrCreate([
                'shop_id' => $product->shop_id,
                'name' => $name,
            ]);
            $variant->optionValues()->create([
                'shop_id' => $product->shop_id,
                'product_id' => $product->id,
                'product_variant_option_id' => $option->id,
                'value' => $value,
            ]);
        }

        return $variant;
    }
}
