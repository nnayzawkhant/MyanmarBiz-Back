<?php

namespace Tests\Feature;

use App\Enums\InventoryTransactionType;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\StoredFile;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Inventory\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Storage::fake('public');
    }

    public function test_shop_owner_can_create_update_list_and_delete_products(): void
    {
        [$owner, $shop, $token] = $this->makeShopOwner();
        $category = Category::factory()->create(['shop_id' => $shop->id, 'status' => 'active']);
        $image = $this->productImage($shop, $owner);

        $created = $this->withToken($token)->postJson('/api/v1/shop/products', [
            'shop_id' => Shop::factory()->create()->id,
            'category_id' => $category->id,
            'name' => 'Myanmar Cotton Shirt',
            'sku' => 'SHIRT-001',
            'selling_price' => '25000.00',
            'cost_price' => '12000.00',
            'compare_price' => '30000.00',
            'status' => 'active',
            'is_featured' => true,
            'image_file_ids' => [$image->id],
        ])->assertCreated()
            ->assertJsonPath('data.product.slug', 'myanmar-cotton-shirt')
            ->assertJsonPath('data.product.selling_price', '25000.00')
            ->assertJsonPath('data.product.cost_price', '12000.00')
            ->assertJsonPath('data.product.images.0.id', $image->id);

        $productId = $created->json('data.product.id');
        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'shop_id' => $shop->id,
            'selling_price' => '25000.00',
        ]);
        $this->assertDatabaseHas('product_images', [
            'shop_id' => $shop->id,
            'product_id' => $productId,
            'file_id' => $image->id,
        ]);

        $this->withToken($token)->putJson("/api/v1/shop/products/{$productId}", [
            'selling_price' => '26000.00',
            'name' => 'Myanmar Cotton Shirt Premium',
        ])->assertOk()
            ->assertJsonPath('data.product.slug', 'myanmar-cotton-shirt-premium')
            ->assertJsonPath('data.product.selling_price', '26000.00');

        $this->withToken($token)->getJson('/api/v1/shop/products?search=premium&min_price=25000&max_price=27000&featured=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $productId);

        $this->withToken($token)->deleteJson("/api/v1/shop/products/{$productId}")
            ->assertOk();
        $this->assertSoftDeleted('products', ['id' => $productId]);
    }

    public function test_product_sku_and_slug_are_unique_per_shop(): void
    {
        [$owner, $shop, $token] = $this->makeShopOwner();

        $this->withToken($token)->postJson('/api/v1/shop/products', [
            'name' => 'First Product',
            'sku' => 'UNIQUE-001',
            'slug' => 'first-product',
            'selling_price' => '100.00',
        ])->assertCreated();

        $this->withToken($token)->postJson('/api/v1/shop/products', [
            'name' => 'Second Product',
            'sku' => 'UNIQUE-001',
            'selling_price' => '120.00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['sku']);

        $this->withToken($token)->postJson('/api/v1/shop/products', [
            'name' => 'Third Product',
            'sku' => 'UNIQUE-003',
            'slug' => 'first-product',
            'selling_price' => '130.00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['slug']);

        $this->assertSame(1, Product::query()->where('shop_id', $shop->id)->count());
    }

    public function test_shop_product_search_matches_variant_sku_and_barcode(): void
    {
        [, $shop, $token] = $this->makeShopOwner();
        $product = Product::factory()->active()->create(['shop_id' => $shop->id]);
        $product->variants()->create([
            'shop_id' => $shop->id,
            'sku' => 'VARIANT-SCAN-001',
            'barcode' => '1234567890123',
            'price' => '250.00',
            'cost_price' => '100.00',
            'track_inventory' => true,
            'allow_backorder' => false,
            'status' => 'active',
        ]);

        foreach (['VARIANT-SCAN-001', '1234567890123'] as $code) {
            $this->withToken($token)->getJson('/api/v1/shop/products?status=active&search='.$code)
                ->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath('data.0.id', $product->id);
        }
    }

    public function test_product_rejects_foreign_categories_and_product_images(): void
    {
        [$owner, $shop, $token] = $this->makeShopOwner();
        $otherShop = Shop::factory()->active()->create();
        $foreignCategory = Category::factory()->create(['shop_id' => $otherShop->id]);
        $foreignImage = $this->productImage($otherShop, $owner);

        $this->withToken($token)->postJson('/api/v1/shop/products', [
            'name' => 'Invalid Product',
            'sku' => 'INVALID-001',
            'selling_price' => '100.00',
            'category_id' => $foreignCategory->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['category_id']);

        $this->withToken($token)->postJson('/api/v1/shop/products', [
            'name' => 'Invalid Image Product',
            'sku' => 'INVALID-002',
            'selling_price' => '100.00',
            'image_file_ids' => [$foreignImage->id],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['image_file_ids.0']);

        $this->assertDatabaseCount('products', 0);
    }

    public function test_product_routes_are_scoped_to_the_current_shop(): void
    {
        [$ownerA, $shopA, $tokenA] = $this->makeShopOwner();
        [$ownerB, $shopB] = $this->makeShopOwner();
        $foreignProduct = Product::factory()->create([
            'shop_id' => $shopB->id,
            'name' => 'Shop B private product',
        ]);

        $this->withToken($tokenA)->getJson("/api/v1/shop/products/{$foreignProduct->id}")
            ->assertNotFound();
        $this->withToken($tokenA)->putJson("/api/v1/shop/products/{$foreignProduct->id}", [
            'name' => 'Tampered',
        ])->assertNotFound();
        $this->withToken($tokenA)->deleteJson("/api/v1/shop/products/{$foreignProduct->id}")
            ->assertNotFound();
        $this->withToken($tokenA)->getJson('/api/v1/shop/products')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->assertSame($shopB->id, $foreignProduct->fresh()->shop_id);
        $this->assertNotSame($ownerA->id, $ownerB->id);
        $this->assertSame($shopA->id, $ownerA->memberships()->firstOrFail()->shop_id);
    }

    public function test_storefront_only_shows_active_tenant_products_and_hides_internal_cost(): void
    {
        $shop = Shop::factory()->active()->create();
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'product-storefront-example.com',
        ]);
        $category = Category::factory()->create(['shop_id' => $shop->id, 'status' => 'active']);
        $active = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'category_id' => $category->id,
            'name' => 'Featured Linen Shirt',
            'slug' => 'featured-linen-shirt',
            'is_featured' => true,
            'cost_price' => '500.00',
            'selling_price' => '1200.00',
        ]);
        app(InventoryService::class)->recordChange(
            $active,
            null,
            InventoryTransactionType::OpeningStock,
            '10.000',
            'Initial product stock',
        );
        Product::factory()->create([
            'shop_id' => $shop->id,
            'name' => 'Draft Shirt',
            'status' => 'draft',
        ]);
        $image = $this->productImage($shop, null);
        $active->images()->attach($image->id, ['shop_id' => $shop->id, 'sort_order' => 0]);

        $this->getJson("http://{$domain->domain}/api/v1/storefront/products?category_id={$category->id}&min_price=1000&featured=1")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.slug', 'featured-linen-shirt')
            ->assertJsonPath('data.0.selling_price', '1200.00')
            ->assertJsonMissingPath('data.0.cost_price')
            ->assertJsonMissingPath('data.0.sku')
            ->assertJsonPath('data.0.images.0.url', Storage::disk('public')->url($image->path));

        $this->getJson("http://{$domain->domain}/api/v1/storefront/products/featured-linen-shirt")
            ->assertOk()
            ->assertJsonPath('data.product.id', $active->id)
            ->assertJsonMissingPath('data.product.cost_price');
    }

    public function test_storefront_cannot_retrieve_products_from_another_shop_or_inactive_category(): void
    {
        $shopA = Shop::factory()->active()->create();
        $shopB = Shop::factory()->active()->create();
        $domainA = ShopDomain::factory()->active()->create([
            'shop_id' => $shopA->id,
            'domain' => 'shop-a-products-example.com',
        ]);
        $foreignProduct = Product::factory()->active()->create([
            'shop_id' => $shopB->id,
            'slug' => 'foreign-product',
        ]);
        $inactiveCategory = Category::factory()->inactive()->create(['shop_id' => $shopA->id]);
        Product::factory()->active()->create([
            'shop_id' => $shopA->id,
            'category_id' => $inactiveCategory->id,
            'slug' => 'inactive-category-product',
        ]);

        $this->getJson("http://{$domainA->domain}/api/v1/storefront/products/{$foreignProduct->slug}")
            ->assertNotFound();
        $this->getJson("http://{$domainA->domain}/api/v1/storefront/products/inactive-category-product")
            ->assertNotFound();
    }

    public function test_product_prices_require_decimal_precision_and_ignore_client_shop_id(): void
    {
        [$owner, $shop, $token] = $this->makeShopOwner();

        $this->withToken($token)->postJson('/api/v1/shop/products', [
            'shop_id' => Shop::factory()->create()->id,
            'name' => 'Bad Price',
            'sku' => 'BAD-PRICE',
            'selling_price' => '1.234',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['selling_price']);

        $created = $this->withToken($token)->postJson('/api/v1/shop/products', [
            'shop_id' => Shop::factory()->create()->id,
            'name' => 'Correct Price',
            'sku' => 'GOOD-PRICE',
            'selling_price' => '123.45',
        ])->assertCreated();

        $this->assertDatabaseHas('products', [
            'id' => $created->json('data.product.id'),
            'shop_id' => $shop->id,
            'selling_price' => '123.45',
        ]);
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

        return [$owner, $shop, $owner->createToken('test', ['api'])->plainTextToken];
    }

    private function productImage(Shop $shop, ?User $uploader): StoredFile
    {
        $path = "shops/{$shop->id}/product_image/".str()->uuid().'/optimized.png';
        Storage::disk('public')->put($path, 'image');

        return StoredFile::query()->create([
            'uuid' => (string) str()->uuid(),
            'shop_id' => $shop->id,
            'uploaded_by' => $uploader?->id,
            'disk' => 'public',
            'path' => $path,
            'original_name' => 'product.png',
            'filename' => 'optimized.png',
            'mime_type' => 'image/png',
            'extension' => 'png',
            'size' => 5,
            'visibility' => 'public',
            'category' => 'product_image',
        ]);
    }
}
