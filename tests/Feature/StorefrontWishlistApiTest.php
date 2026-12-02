<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontWishlistApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        $this->seed();
    }

    public function test_customer_can_add_list_and_remove_a_product_idempotently(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->request($token)->getJson("http://{$host}/api/v1/storefront/wishlist")
            ->assertOk()
            ->assertJsonPath('data.count', 0)
            ->assertJsonPath('data.items', []);

        $itemId = $this->request($token)
            ->postJson("http://{$host}/api/v1/storefront/wishlist/items", [
                'product_id' => $product->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.item.product.id', $product->id)
            ->assertJsonPath('data.item.product.is_available', true)
            ->json('data.item.id');

        $this->request($token)
            ->postJson("http://{$host}/api/v1/storefront/wishlist/items", [
                'product_id' => $product->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.item.id', $itemId);

        $this->request($token)->getJson("http://{$host}/api/v1/storefront/wishlist")
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.items.0.product.name', $product->name);

        $this->request($token)
            ->deleteJson("http://{$host}/api/v1/storefront/wishlist/items/{$itemId}")
            ->assertOk();

        $this->assertDatabaseCount('wishlist_items', 0);
    }

    public function test_wishlist_is_isolated_by_customer_and_shop(): void
    {
        [$shopA, $hostA] = $this->makeShop();
        [$shopB, $hostB] = $this->makeShop();
        $customerA = $this->makeCustomer();
        $customerB = $this->makeCustomer();
        $productA = Product::factory()->active()->create(['shop_id' => $shopA->id, 'track_inventory' => false]);
        $productB = Product::factory()->active()->create(['shop_id' => $shopB->id, 'track_inventory' => false]);
        $tokenA = $customerA->createToken('test', ['api'])->plainTextToken;
        $tokenB = $customerB->createToken('test', ['api'])->plainTextToken;

        $itemId = $this->request($tokenA)
            ->postJson("http://{$hostA}/api/v1/storefront/wishlist/items", [
                'product_id' => $productA->id,
            ])
            ->assertCreated()
            ->json('data.item.id');

        $this->request($tokenB)->getJson("http://{$hostA}/api/v1/storefront/wishlist")
            ->assertOk()
            ->assertJsonPath('data.count', 0);
        $this->request($tokenA)->getJson("http://{$hostB}/api/v1/storefront/wishlist")
            ->assertOk()
            ->assertJsonPath('data.count', 0);

        $this->request($tokenB)
            ->deleteJson("http://{$hostA}/api/v1/storefront/wishlist/items/{$itemId}")
            ->assertNotFound();

        $this->request($tokenA)
            ->postJson("http://{$hostA}/api/v1/storefront/wishlist/items", [
                'product_id' => $productB->id,
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('wishlist_items', [
            'id' => $itemId,
            'shop_id' => $shopA->id,
            'product_id' => $productA->id,
        ]);
    }

    public function test_deleted_product_is_present_as_unavailable_and_can_be_removed(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $token = $user->createToken('test', ['api'])->plainTextToken;
        $itemId = $this->request($token)
            ->postJson("http://{$host}/api/v1/storefront/wishlist/items", [
                'product_id' => $product->id,
            ])
            ->assertCreated()
            ->json('data.item.id');

        $product->delete();

        $this->request($token)->getJson("http://{$host}/api/v1/storefront/wishlist")
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.items.0.product.is_available', false);
        $this->request($token)
            ->deleteJson("http://{$host}/api/v1/storefront/wishlist/items/{$itemId}")
            ->assertOk();
    }

    public function test_customer_cannot_supply_tenant_or_customer_identity(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $product = Product::factory()->active()->create(['shop_id' => $shop->id]);
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->request($token)
            ->postJson("http://{$host}/api/v1/storefront/wishlist/items", [
                'product_id' => $product->id,
                'shop_id' => $shop->id,
                'customer_id' => 999,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shop_id', 'customer_id']);
    }

    public function test_guest_cannot_access_wishlist(): void
    {
        [, $host] = $this->makeShop();

        $this->getJson("http://{$host}/api/v1/storefront/wishlist")->assertUnauthorized();
        $this->postJson("http://{$host}/api/v1/storefront/wishlist/items", [
            'product_id' => 1,
        ])->assertUnauthorized();
    }

    private function makeShop(): array
    {
        $shop = Shop::factory()->active()->create();
        $host = 'wishlist-'.$shop->id.'.myanmarbiz.com';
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

    private function request(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }
}
