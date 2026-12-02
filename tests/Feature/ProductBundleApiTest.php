<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductBundleApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_shop_owner_can_create_list_and_delete_a_product_bundle(): void
    {
        [$owner, $shop, $token] = $this->makeShopOwner();
        $category = Category::factory()->create(['shop_id' => $shop->id, 'status' => 'active']);
        $product = Product::factory()->create([
            'shop_id' => $shop->id,
            'category_id' => $category->id,
            'name' => 'Bundle Item',
            'selling_price' => '100.00',
            'status' => 'active',
        ]);

        $created = $this->withToken($token)->postJson('/api/v1/shop/bundles', [
            'name' => 'Starter Bundle',
            'status' => 'active',
            'pricing_mode' => 'fixed',
            'selling_price' => '80.00',
            'featured' => true,
            'items' => [
                ['product_id' => $product->id, 'quantity' => '2.000'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.bundle.name', 'Starter Bundle')
            ->assertJsonPath('data.bundle.selling_price', '80.00');

        $this->withToken($token)->getJson('/api/v1/shop/bundles')
            ->assertOk()
            ->assertJsonPath('data.0.id', $created->json('data.bundle.id'));

        $this->withToken($token)->deleteJson('/api/v1/shop/bundles/'.$created->json('data.bundle.id'))
            ->assertOk();
    }

    public function test_percentage_bundle_selling_price_is_calculated_by_the_backend(): void
    {
        [$owner, $shop, $token] = $this->makeShopOwner();
        $product = Product::factory()->create([
            'shop_id' => $shop->id,
            'name' => 'Percentage Item',
            'selling_price' => '100.00',
            'status' => 'active',
        ]);

        $this->withToken($token)->postJson('/api/v1/shop/bundles', [
            'name' => 'Twenty Percent Bundle',
            'status' => 'active',
            'pricing_mode' => 'percentage',
            'discount_value' => '20',
            'items' => [
                ['product_id' => $product->id, 'quantity' => '1.000'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.bundle.selling_price', '80.00');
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
}
