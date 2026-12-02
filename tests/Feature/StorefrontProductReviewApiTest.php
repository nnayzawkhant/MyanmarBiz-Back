<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\ShopDomain;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Customer\StorefrontCustomerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontProductReviewApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        $this->seed();
    }

    public function test_public_review_list_contains_only_approved_reviews_and_authoritative_summary(): void
    {
        [$shop, $host] = $this->makeShop();
        $product = $this->makeProduct($shop);
        $firstCustomer = $this->makeShopCustomer($shop);
        $secondCustomer = $this->makeShopCustomer($shop);
        $thirdCustomer = $this->makeShopCustomer($shop);
        $this->makeReview($shop, $product, $firstCustomer, 5, 'Excellent.');
        $this->makeReview($shop, $product, $secondCustomer, 4, 'Good.', 'approved');
        $this->makeReview($shop, $product, $thirdCustomer, 1, 'Waiting.', 'pending');

        $this->getJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews")
            ->assertOk()
            ->assertJsonPath('meta.rating_summary.average_rating', 4.5)
            ->assertJsonPath('meta.rating_summary.total_reviews', 2)
            ->assertJsonPath('meta.rating_summary.distribution.5', 1)
            ->assertJsonPath('meta.rating_summary.distribution.4', 1)
            ->assertJsonPath('data.0.content', 'Good.')
            ->assertJsonMissing(['content' => 'Waiting.'])
            ->assertJsonMissingPath('data.0.customer_email');
    }

    public function test_customer_can_review_a_delivered_purchase_once_and_new_review_waits_for_approval(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $product = $this->makeProduct($shop);
        $profile = $this->makeShopCustomer($shop, $user);
        $this->makeOrderItem($shop, $product, $profile, 'delivered');
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->request($token)
            ->getJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews/eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.reason', null);

        $this->request($token)
            ->postJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews", [
                'rating' => 5,
                'content' => 'Excellent quality and fast delivery.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.review.status', 'pending')
            ->assertJsonPath('message', 'Your review was submitted and is waiting for approval.');

        $this->request($token)
            ->getJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews/eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.reason', 'already_reviewed')
            ->assertJsonPath('data.review.status', 'pending');

        $this->request($token)
            ->getJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews")
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.rating_summary.total_reviews', 0);

        $this->request($token)
            ->postJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews", [
                'rating' => 5,
                'content' => 'A duplicate review.',
            ])
            ->assertStatus(409);

        $this->assertDatabaseCount('product_reviews', 1);
    }

    public function test_completed_orders_are_eligible_for_reviews(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $product = $this->makeProduct($shop);
        $profile = $this->makeShopCustomer($shop, $user);
        $this->makeOrderItem($shop, $product, $profile, 'completed');
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->request($token)
            ->getJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews/eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', true);
    }

    public function test_review_requires_delivered_or_completed_purchase_and_valid_customer_fields(): void
    {
        [$shop, $host] = $this->makeShop();
        $user = $this->makeCustomer();
        $product = $this->makeProduct($shop);
        $profile = $this->makeShopCustomer($shop, $user);
        $this->makeOrderItem($shop, $product, $profile, 'processing');
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->request($token)
            ->getJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews/eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.reason', 'purchase_not_completed');

        $this->request($token)
            ->postJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews", [
                'rating' => 6,
                'content' => 'Valid enough text.',
                'status' => 'approved',
                'customer_id' => 999,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rating', 'status', 'customer_id']);

        $this->request($token)
            ->postJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews", [
                'rating' => 5,
                'content' => 'Not eligible.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product']);
    }

    public function test_review_routes_enforce_authentication_and_tenant_product_scope(): void
    {
        [$shopA, $hostA] = $this->makeShop();
        [$shopB] = $this->makeShop();
        $productA = $this->makeProduct($shopA);
        $productB = $this->makeProduct($shopB);
        $user = $this->makeCustomer();
        $token = $user->createToken('test', ['api'])->plainTextToken;

        $this->withHeader('Host', $hostA)
            ->postJson("/api/v1/storefront/products/{$productA->slug}/reviews", [
                'rating' => 4,
                'content' => 'Should require sign in.',
            ])
            ->assertUnauthorized();
        $this->getJson("http://{$hostA}/api/v1/storefront/products/{$productB->slug}/reviews")
            ->assertNotFound();
        $this->request($token)
            ->getJson("http://{$hostA}/api/v1/storefront/products/{$productB->slug}/reviews/eligibility")
            ->assertNotFound();

        $this->assertDatabaseCount('product_reviews', 0);
    }

    public function test_reviews_are_paginated(): void
    {
        [$shop, $host] = $this->makeShop();
        $product = $this->makeProduct($shop);
        foreach (range(1, 6) as $rating) {
            $customer = $this->makeShopCustomer($shop);
            $this->makeReview($shop, $product, $customer, (($rating - 1) % 5) + 1, "Review {$rating}", 'approved');
        }

        $this->getJson("http://{$host}/api/v1/storefront/products/{$product->slug}/reviews?per_page=2&page=2")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 6);
    }

    private function makeShop(): array
    {
        $shop = Shop::factory()->active()->create();
        $host = 'reviews-'.$shop->id.'.myanmarbiz.com';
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

    private function makeProduct(Shop $shop): Product
    {
        return Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
    }

    private function makeShopCustomer(Shop $shop, ?User $user = null): ShopCustomer
    {
        $user ??= $this->makeCustomer();

        return app(StorefrontCustomerService::class)->resolve($user, $shop);
    }

    private function makeReview(
        Shop $shop,
        Product $product,
        ShopCustomer $customer,
        int $rating,
        string $content,
        string $status = 'approved',
    ): ProductReview {
        return ProductReview::query()->create([
            'shop_id' => $shop->id,
            'shop_customer_id' => $customer->id,
            'product_id' => $product->id,
            'rating' => $rating,
            'content' => $content,
            'status' => $status,
        ]);
    }

    private function makeOrderItem(Shop $shop, Product $product, ShopCustomer $customer, string $status): void
    {
        $order = Order::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $customer->customer_id,
            'shop_customer_id' => $customer->id,
            'order_number' => 'REV-'.strtoupper(bin2hex(random_bytes(5))),
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'manual',
            'currency' => $shop->currency,
            'subtotal' => '100.00',
            'discount_total' => '0.00',
            'shipping_fee' => '0.00',
            'tax_total' => '0.00',
            'total' => '100.00',
            'shipping_address' => ['line1' => 'Customer address'],
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'customer_email' => $customer->email,
            'placed_at' => now(),
        ]);
        OrderItem::query()->create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => '1.000',
            'unit_price' => '100.00',
            'subtotal' => '100.00',
        ]);
    }

    private function request(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }
}
