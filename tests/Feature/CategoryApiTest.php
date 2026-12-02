<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    public function test_shop_owner_can_create_nested_categories_and_list_with_search_and_sorting(): void
    {
        [$owner, $shop, $token] = $this->makeShopOwner();

        $root = $this->withToken($token)->postJson('/api/v1/shop/categories', [
            'name' => 'Fashion',
            'sort_order' => 2,
        ])->assertCreated()
            ->assertJsonPath('data.category.slug', 'fashion')
            ->assertJsonPath('data.category.parent_id', null);

        $rootId = $root->json('data.category.id');
        $this->withToken($token)->postJson('/api/v1/shop/categories', [
            'name' => 'Men',
            'parent_id' => $rootId,
        ])->assertCreated()
            ->assertJsonPath('data.category.parent_id', $rootId);

        $this->withToken($token)->postJson('/api/v1/shop/categories', [
            'name' => 'Home',
            'sort_order' => 1,
        ])->assertCreated();

        $this->withToken($token)->getJson('/api/v1/shop/categories?search=men&sort=name&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Men')
            ->assertJsonPath('meta.per_page', 1);

        $this->assertSame($shop->id, Category::whereKey($rootId)->value('shop_id'));
    }

    public function test_category_slugs_are_unique_per_shop_and_generated_slugs_are_disambiguated(): void
    {
        [$owner, $shop, $token] = $this->makeShopOwner();

        $this->withToken($token)->postJson('/api/v1/shop/categories', [
            'name' => 'Women',
            'slug' => 'women',
        ])->assertCreated();

        $this->withToken($token)->postJson('/api/v1/shop/categories', [
            'name' => 'Different name',
            'slug' => 'women',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['slug']);

        $this->withToken($token)->postJson('/api/v1/shop/categories', [
            'name' => 'Women',
        ])->assertCreated()
            ->assertJsonPath('data.category.slug', 'women-1');

        $otherShop = Shop::factory()->active()->create();
        $this->assertDatabaseHas('categories', [
            'shop_id' => $shop->id,
            'slug' => 'women',
        ]);
        $this->assertDatabaseMissing('categories', [
            'shop_id' => $otherShop->id,
            'slug' => 'women',
        ]);
    }

    public function test_parent_validation_rejects_other_shop_parent_and_circular_relationships(): void
    {
        [$owner, $shop, $token] = $this->makeShopOwner();
        $otherShop = Shop::factory()->active()->create();
        $foreignParent = Category::factory()->create(['shop_id' => $otherShop->id]);
        $parent = Category::factory()->create(['shop_id' => $shop->id, 'name' => 'Parent']);
        $child = Category::factory()->create([
            'shop_id' => $shop->id,
            'parent_id' => $parent->id,
            'name' => 'Child',
        ]);

        $this->withToken($token)->postJson('/api/v1/shop/categories', [
            'name' => 'Invalid child',
            'parent_id' => $foreignParent->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);

        $this->withToken($token)->putJson("/api/v1/shop/categories/{$parent->id}", [
            'parent_id' => $child->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);

        $this->withToken($token)->putJson("/api/v1/shop/categories/{$parent->id}", [
            'parent_id' => $parent->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);
    }

    public function test_categories_are_tenant_scoped_for_read_update_and_delete(): void
    {
        [$ownerA, $shopA, $tokenA] = $this->makeShopOwner();
        [$ownerB, $shopB] = $this->makeShopOwner();
        $categoryB = Category::factory()->create(['shop_id' => $shopB->id]);

        $this->withToken($tokenA)->getJson("/api/v1/shop/categories/{$categoryB->id}")
            ->assertNotFound();
        $this->withToken($tokenA)->putJson("/api/v1/shop/categories/{$categoryB->id}", [
            'name' => 'Hijacked',
        ])->assertNotFound();
        $this->withToken($tokenA)->deleteJson("/api/v1/shop/categories/{$categoryB->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('categories', [
            'id' => $categoryB->id,
            'shop_id' => $shopB->id,
            'name' => $categoryB->name,
        ]);
        $this->assertSame($shopA->id, $ownerA->memberships()->firstOrFail()->shop_id);
        $this->assertNotSame($ownerA->id, $ownerB->id);
    }

    public function test_only_categories_with_no_children_can_be_deleted(): void
    {
        [$owner, $shop, $token] = $this->makeShopOwner();
        $parent = Category::factory()->create(['shop_id' => $shop->id]);
        Category::factory()->create(['shop_id' => $shop->id, 'parent_id' => $parent->id]);

        $this->withToken($token)->deleteJson("/api/v1/shop/categories/{$parent->id}")
            ->assertUnprocessable();
        $this->assertDatabaseHas('categories', ['id' => $parent->id, 'deleted_at' => null]);
    }

    public function test_storefront_returns_active_categories_as_a_nested_tree(): void
    {
        $shop = Shop::factory()->active()->create();
        $domain = ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => 'category-storefront-example.com',
        ]);
        $root = Category::factory()->create([
            'shop_id' => $shop->id,
            'name' => 'Fashion',
            'status' => 'active',
        ]);
        $child = Category::factory()->create([
            'shop_id' => $shop->id,
            'parent_id' => $root->id,
            'name' => 'Men',
            'status' => 'active',
        ]);
        Category::factory()->inactive()->create([
            'shop_id' => $shop->id,
            'parent_id' => $root->id,
            'name' => 'Hidden',
        ]);
        Category::factory()->inactive()->create(['shop_id' => $shop->id, 'name' => 'Hidden root']);

        $this->getJson("http://{$domain->domain}/api/v1/storefront/categories")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $root->id)
            ->assertJsonPath('data.0.children.0.id', $child->id)
            ->assertJsonMissing(['name' => 'Hidden'])
            ->assertJsonMissing(['name' => 'Hidden root']);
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
