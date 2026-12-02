<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Discount;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DiscountApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        $this->seed();
    }

    public function test_shop_owner_can_manage_discount_and_target_tenant_records(): void
    {
        [$shop, $host, $owner, $token] = $this->makeShopOwner('discount-owner');
        $category = Category::factory()->create(['shop_id' => $shop->id]);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'category_id' => $category->id,
        ]);

        $created = $this->withToken($token)->postJson("http://{$host}/api/v1/shop/discounts", [
            'name' => 'Summer sale',
            'code' => '  summer-10 ',
            'type' => 'percentage',
            'value' => '10.00',
            'minimum_order_amount' => '100.00',
            'maximum_discount_amount' => '50.00',
            'start_at' => now()->addDay()->toISOString(),
            'end_at' => now()->addDays(10)->toISOString(),
            'usage_limit' => 100,
            'customer_limit' => 1,
            'status' => 'active',
            'product_ids' => [$product->id],
            'category_ids' => [$category->id],
        ])->assertCreated()
            ->assertJsonPath('data.discount.name', 'Summer sale')
            ->assertJsonPath('data.discount.code', 'SUMMER-10')
            ->assertJsonPath('data.discount.product_ids.0', $product->id)
            ->assertJsonPath('data.discount.category_ids.0', $category->id);

        $discountId = $created->json('data.discount.id');
        $this->assertDatabaseHas('discounts', [
            'id' => $discountId,
            'shop_id' => $shop->id,
            'minimum_subtotal' => '100.00',
            'maximum_discount' => '50.00',
            'per_customer_limit' => 1,
        ]);

        $this->withToken($token)->putJson("http://{$host}/api/v1/shop/discounts/{$discountId}", [
            'status' => 'inactive',
            'product_ids' => [],
        ])->assertOk()
            ->assertJsonPath('data.discount.status', 'inactive')
            ->assertJsonPath('data.discount.product_ids', []);

        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/discounts")
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
        $this->withToken($token)->deleteJson("http://{$host}/api/v1/shop/discounts/{$discountId}")
            ->assertOk();
        $this->assertSoftDeleted('discounts', ['id' => $discountId]);
        $this->assertDatabaseHas('audit_logs', [
            'shop_id' => $shop->id,
            'user_id' => $owner->id,
            'module' => 'discounts',
            'action' => 'discount.deleted',
            'entity_id' => $discountId,
        ]);
    }

    public function test_discount_management_rejects_non_owner_and_cross_shop_records(): void
    {
        [$shop, $host, , $ownerToken] = $this->makeShopOwner('discount-owner-a');
        [$otherShop] = $this->makeShopOwner('discount-owner-b');
        $otherProduct = Product::factory()->active()->create(['shop_id' => $otherShop->id]);
        $otherDiscount = Discount::query()->create([
            'shop_id' => $otherShop->id,
            'name' => 'Other tenant promotion',
            'code' => 'OTHER',
            'type' => 'fixed',
            'value' => '5.00',
            'status' => 'active',
        ]);
        $member = User::factory()->create();
        $shop->members()->create([
            'user_id' => $member->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::query()->create([
            'user_id' => $member->id,
            'role_id' => Role::query()->where('slug', 'shop-manager')->value('id'),
            'shop_id' => $shop->id,
        ]);
        $memberToken = $member->createToken('discount-manager', ['api'])->plainTextToken;

        $this->withToken($memberToken)->getJson("http://{$host}/api/v1/shop/discounts")
            ->assertForbidden();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->getJson("http://{$host}/api/v1/shop/discounts/{$otherDiscount->id}")
            ->assertNotFound();
        $this->withToken($ownerToken)->postJson("http://{$host}/api/v1/shop/discounts", [
            'name' => 'Invalid targeting',
            'code' => 'CROSS-SHOP',
            'type' => 'fixed',
            'value' => '5.00',
            'product_ids' => [$otherProduct->id],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['product_ids.0']);

        $this->assertDatabaseMissing('discounts', [
            'shop_id' => $shop->id,
            'code' => 'CROSS-SHOP',
        ]);
    }

    public function test_discount_code_is_unique_per_shop_and_client_cannot_set_tenant_or_usage(): void
    {
        [$shop, $host, , $token] = $this->makeShopOwner('discount-owner-unique');
        Discount::query()->create([
            'shop_id' => $shop->id,
            'name' => 'Existing',
            'code' => 'DUPLICATE',
            'type' => 'fixed',
            'value' => '1.00',
            'status' => 'active',
        ]);

        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/discounts", [
            'name' => 'Duplicate',
            'code' => 'duplicate',
            'type' => 'fixed',
            'value' => '1.00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/discounts", [
            'name' => 'Forged tenant',
            'code' => 'FORGED',
            'type' => 'fixed',
            'value' => '1.00',
            'shop_id' => $shop->id,
            'usage_count' => 50,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['shop_id', 'usage_count']);
    }

    /** @return array{Shop, string, User, string} */
    private function makeShopOwner(string $prefix): array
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
        $host = $prefix.'-'.$shop->id.'.myanmarbiz.com';
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => $host,
            'type' => 'subdomain',
        ]);

        return [$shop, $host, $owner, $owner->createToken('discount-owner', ['api'])->plainTextToken];
    }
}
