<?php

namespace Tests\Feature;

use App\Enums\InventoryTransactionType;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Inventory\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontCartApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        $this->seed();
    }

    public function test_authenticated_customer_can_read_and_manage_a_server_priced_cart(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'selling_price' => '12500.00',
            'track_inventory' => false,
        ]);
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->request($host, $token)->getJson("http://{$host}/api/v1/storefront/cart")
            ->assertOk()
            ->assertJsonPath('data.cart.currency', $shop->currency)
            ->assertJsonPath('data.cart.item_count', 0)
            ->assertJsonPath('data.cart.total', '0.00');

        $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'quantity' => '2.000',
        ])->assertCreated()
            ->assertJsonPath('data.cart.items.0.unit_price', '12500.00')
            ->assertJsonPath('data.cart.items.0.subtotal', '25000.00')
            ->assertJsonPath('data.cart.total_quantity', '2.000')
            ->assertJsonPath('data.cart.subtotal', '25000.00')
            ->assertJsonPath('data.cart.discount', '0.00')
            ->assertJsonPath('data.cart.total', '25000.00');

        $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'quantity' => '1.000',
        ])->assertCreated()
            ->assertJsonPath('data.cart.item_count', 1)
            ->assertJsonPath('data.cart.items.0.quantity', '3.000')
            ->assertJsonPath('data.cart.total', '37500.00');

        $itemId = $this->request($host, $token)
            ->getJson("http://{$host}/api/v1/storefront/cart")
            ->json('data.cart.items.0.id');
        $this->request($host, $token)->putJson("http://{$host}/api/v1/storefront/cart/items/{$itemId}", [
            'quantity' => '4.000',
        ])->assertOk()
            ->assertJsonPath('data.cart.total', '50000.00');

        $this->assertDatabaseHas('cart_items', [
            'product_id' => $product->id,
            'unit_price' => '12500.00',
            'quantity' => '4.000',
        ]);

        $this->request($host, $token)->deleteJson("http://{$host}/api/v1/storefront/cart/items/{$itemId}")
            ->assertOk()
            ->assertJsonPath('data.cart.item_count', 0);

        $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'quantity' => '1.000',
        ])->assertCreated();
        $this->request($host, $token)->deleteJson("http://{$host}/api/v1/storefront/cart")
            ->assertOk()
            ->assertJsonPath('data.cart.item_count', 0);
    }

    public function test_client_cannot_supply_price_or_calculated_cart_amounts(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'quantity' => '1',
            'unit_price' => '0.01',
            'subtotal' => '0.01',
            'discount' => '9999.99',
            'total' => '0.01',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['unit_price', 'subtotal', 'discount', 'total']);

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_stock_is_checked_for_add_and_quantity_update(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $token = $user->createToken('test', ['api'])->plainTextToken;
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => true,
            'allow_backorder' => false,
        ]);
        app(InventoryService::class)->recordChange(
            $product,
            null,
            InventoryTransactionType::OpeningStock,
            '2.500',
            'Initial stock',
        );

        $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'quantity' => '2.501',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);

        $itemId = $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'quantity' => '2.000',
        ])->assertCreated()
            ->json('data.cart.items.0.id');

        $this->request($host, $token)->putJson("http://{$host}/api/v1/storefront/cart/items/{$itemId}", [
            'quantity' => '3.000',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);

        $this->assertDatabaseHas('inventories', [
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => '2.500',
            'reserved_quantity' => '0.000',
        ]);
    }

    public function test_variants_require_a_valid_product_owned_selection_and_use_variant_price(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $token = $user->createToken('test', ['api'])->plainTextToken;
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $variant = $product->variants()->create([
            'shop_id' => $shop->id,
            'sku' => 'CART-VARIANT-1',
            'price' => '7250.00',
            'cost_price' => '3000.00',
            'track_inventory' => false,
            'allow_backorder' => false,
            'status' => 'active',
        ]);
        $otherShop = Shop::factory()->active()->create();
        $foreignProduct = Product::factory()->active()->create(['shop_id' => $otherShop->id]);
        $foreignVariant = $foreignProduct->variants()->create([
            'shop_id' => $otherShop->id,
            'sku' => 'CART-VARIANT-2',
            'price' => '8000.00',
            'cost_price' => '3000.00',
            'track_inventory' => false,
            'status' => 'active',
        ]);

        $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'quantity' => '1.000',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['variant_id']);

        $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'variant_id' => $foreignVariant->id,
            'quantity' => '1.000',
        ])->assertNotFound();

        $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => '2.000',
        ])->assertCreated()
            ->assertJsonPath('data.cart.items.0.unit_price', '7250.00')
            ->assertJsonPath('data.cart.total', '14500.00');

        $outOfStockVariant = $product->variants()->create([
            'shop_id' => $shop->id,
            'sku' => 'CART-VARIANT-EMPTY',
            'price' => '8000.00',
            'cost_price' => '3000.00',
            'track_inventory' => true,
            'allow_backorder' => false,
            'status' => 'active',
        ]);
        $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'variant_id' => $outOfStockVariant->id,
            'quantity' => '1.000',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);
    }

    public function test_inactive_or_foreign_products_and_foreign_cart_items_are_not_accessible(): void
    {
        [$shop, $host] = $this->makeShop();
        $userA = $this->makeCustomer();
        $tokenA = $userA->createToken('customer-a', ['api'])->plainTextToken;
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $foreignProduct = Product::factory()->active()->create([
            'track_inventory' => false,
        ]);

        $this->request($host, $tokenA)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $foreignProduct->id,
            'quantity' => '1',
        ])->assertNotFound();

        $this->request($host, $tokenA)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'quantity' => '1',
        ])->assertCreated();
        $itemId = $this->request($host, $tokenA)
            ->getJson("http://{$host}/api/v1/storefront/cart")
            ->json('data.cart.items.0.id');

        $userB = $this->makeCustomer();
        $tokenB = $userB->createToken('customer-b', ['api'])->plainTextToken;
        $this->assertNotSame($userA->getKey(), $userB->getKey());
        $this->request($host, $tokenB)
            ->getJson("http://{$host}/api/v1/auth/me")
            ->assertJsonPath('data.user.id', $userB->getKey());
        $this->request($host, $tokenB)
            ->deleteJson("http://{$host}/api/v1/storefront/cart/items/{$itemId}")
            ->assertNotFound();

        $this->assertDatabaseHas('cart_items', ['id' => $itemId]);

        $product->update(['status' => 'inactive']);
        $this->request($host, $tokenA)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'quantity' => '1',
        ])->assertNotFound();
    }

    public function test_guest_and_users_without_customer_cart_permission_are_rejected(): void
    {
        [, $host] = $this->makeShop();
        $this->getJson("http://{$host}/api/v1/storefront/cart")->assertUnauthorized();

        $user = User::factory()->create();
        $token = $user->createToken('no-customer-role', ['api'])->plainTextToken;
        $this->request($host, $token)->getJson("http://{$host}/api/v1/storefront/cart")
            ->assertForbidden();
    }

    public function test_inventory_tracking_can_be_bypassed_only_when_backorders_are_enabled(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $token = $user->createToken('test', ['api'])->plainTextToken;
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => true,
            'allow_backorder' => true,
        ]);

        $this->request($host, $token)->postJson("http://{$host}/api/v1/storefront/cart/items", [
            'product_id' => $product->id,
            'quantity' => '25.000',
        ])->assertCreated()
            ->assertJsonPath('data.cart.items.0.quantity', '25.000');

        $this->assertDatabaseMissing('inventories', [
            'shop_id' => $shop->id,
            'product_id' => $product->id,
        ]);
    }

    private function makeShop(): array
    {
        $shop = Shop::factory()->active()->create();
        $host = 'shop-'.$shop->id.'.myanmarbiz.com';
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => $host,
            'type' => 'subdomain',
        ]);

        return [$shop, $host];
    }

    private function makeCustomer(): User
    {
        $user = User::factory()->create();
        $role = Role::query()->where('slug', 'customer')->firstOrFail();
        UserRole::query()->create([
            'user_id' => $user->getKey(),
            'role_id' => $role->getKey(),
            'shop_id' => null,
        ]);

        return $user;
    }

    private function request(string $host, string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }
}
