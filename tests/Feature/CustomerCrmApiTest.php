<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Customer\CustomerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CustomerCrmApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    public function test_shop_owner_can_create_update_search_and_segment_customers(): void
    {
        [$shop, $token] = $this->makeShopOwner();
        $created = $this->withToken($token)->postJson('/api/v1/shop/customers', [
            'name' => 'Aye Aye',
            'phone' => '+959123456789',
            'email' => 'aye@example.com',
            'address' => 'Yangon',
        ])->assertCreated()
            ->assertJsonPath('data.customer.name', 'Aye Aye')
            ->assertJsonPath('data.customer.phone', '+959123456789')
            ->assertJsonPath('data.customer.address', 'Yangon')
            ->assertJsonPath('data.customer.status', 'active')
            ->assertJsonPath('data.customer.total_spending', '0.00');

        $customerId = $created->json('data.customer.id');
        $this->assertSame(
            ShopCustomer::query()->findOrFail($customerId)->customer_id,
            $created->json('data.customer.customer_id'),
        );
        $this->assertDatabaseHas('shop_customers', [
            'id' => $customerId,
            'shop_id' => $shop->id,
            'customer_code' => $created->json('data.customer.customer_code'),
        ]);

        $this->withToken($token)->getJson('/api/v1/shop/customers?phone=123456&search=Aye')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $customerId);

        $this->withToken($token)->putJson("/api/v1/shop/customers/{$customerId}", [
            'name' => 'Aye Aye Tun',
            'status' => 'inactive',
        ])->assertOk()
            ->assertJsonPath('data.customer.name', 'Aye Aye Tun')
            ->assertJsonPath('data.customer.status', 'inactive');

        $this->withToken($token)->getJson('/api/v1/shop/customers?status=active')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_customer_profile_can_be_linked_to_multiple_shop_relationships(): void
    {
        [$shopA] = $this->makeShopOwner();
        [$shopB] = $this->makeShopOwner();
        $user = User::factory()->create(['name' => 'Account Customer', 'phone' => '0912345678']);
        $profile = Customer::query()->create(['user_id' => $user->id]);
        $customerA = $this->createShopRelationship($shopA, $profile, 'Customer in Shop A');
        $customerB = $this->createShopRelationship($shopB, $profile, 'Customer in Shop B');

        $this->assertSame(
            $customerA->customer_id,
            $customerB->customer_id,
        );
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('shop_customers', 2);
        $this->assertSame($shopA->id, $customerA->shop_id);
        $this->assertSame($shopB->id, $customerB->shop_id);
    }

    public function test_shop_owner_can_link_a_registered_user_to_a_shop_customer_profile(): void
    {
        [, $token] = $this->makeShopOwner();
        $user = User::factory()->create(['email' => 'linked-customer@example.com']);

        $this->withToken($token)->postJson('/api/v1/shop/customers', [
            'user_id' => $user->id,
            'name' => 'Linked Account',
        ])->assertCreated()
            ->assertJsonPath('data.customer.user_id', $user->id)
            ->assertJsonPath('data.customer.name', 'Linked Account');

        $this->assertDatabaseHas('customers', ['user_id' => $user->id]);
    }

    public function test_customer_addresses_tags_and_notes_support_shop_scoped_crud(): void
    {
        [$shop, $token] = $this->makeShopOwner();
        $customerId = $this->createCustomer($token, 'CRM CRUD Customer');
        $address = $this->withToken($token)->postJson("/api/v1/shop/customers/{$customerId}/addresses", [
            'recipient_name' => 'CRM CRUD Customer',
            'address_line_1' => '12 Main Road',
            'township' => 'Kamayut',
            'city' => 'Yangon',
            'is_default' => true,
        ])->assertCreated()
            ->assertJsonPath('data.address.is_default', true)
            ->json('data.address.id');

        $otherAddress = $this->withToken($token)->postJson("/api/v1/shop/customers/{$customerId}/addresses", [
            'recipient_name' => 'CRM CRUD Customer',
            'address_line_1' => '42 Market Street',
            'is_default' => true,
        ])->assertCreated()
            ->assertJsonPath('data.address.is_default', true)
            ->json('data.address.id');

        $this->assertDatabaseHas('customer_addresses', ['id' => $address, 'is_default' => false]);
        $this->withToken($token)->getJson("/api/v1/shop/customers/{$customerId}/addresses")
            ->assertOk()
            ->assertJsonPath('data.addresses.0.id', $otherAddress);
        $this->withToken($token)->putJson("/api/v1/shop/customers/{$customerId}/addresses/{$address}", [
            'recipient_name' => 'Updated Recipient',
            'address_line_1' => '12 Main Road',
            'is_default' => true,
        ])->assertOk()
            ->assertJsonPath('data.address.recipient_name', 'Updated Recipient');
        $this->assertDatabaseHas('customer_addresses', ['id' => $otherAddress, 'is_default' => false]);

        $tagId = $this->withToken($token)->postJson("/api/v1/shop/customers/{$customerId}/tags", [
            'name' => 'VIP',
            'color' => '#2255AA',
        ])->assertCreated()
            ->assertJsonPath('data.tag.name', 'VIP')
            ->json('data.tag.id');
        $this->withToken($token)->getJson("/api/v1/shop/customers/{$customerId}/tags")
            ->assertOk()
            ->assertJsonPath('data.tags.0.id', $tagId);
        $this->withToken($token)->putJson("/api/v1/shop/customers/{$customerId}/tags/{$tagId}", [
            'name' => 'Priority',
        ])->assertOk()
            ->assertJsonPath('data.tag.name', 'Priority');

        $noteId = $this->withToken($token)->postJson("/api/v1/shop/customers/{$customerId}/notes", [
            'note' => 'Prefers evening deliveries.',
        ])->assertCreated()
            ->assertJsonPath('data.note.note', 'Prefers evening deliveries.')
            ->json('data.note.id');
        $this->withToken($token)->getJson("/api/v1/shop/customers/{$customerId}/notes")
            ->assertOk()
            ->assertJsonPath('data.notes.0.id', $noteId)
            ->assertJsonPath('data.notes.0.author.name', User::query()->findOrFail(
                Shop::query()->findOrFail($shop->id)->owner_id,
            )->name);

        $this->withToken($token)->deleteJson("/api/v1/shop/customers/{$customerId}/addresses/{$otherAddress}")
            ->assertOk();
        $this->withToken($token)->deleteJson("/api/v1/shop/customers/{$customerId}/tags/{$tagId}")
            ->assertOk();
        $this->withToken($token)->deleteJson("/api/v1/shop/customers/{$customerId}/notes/{$noteId}")
            ->assertOk();
        $this->assertSoftDeleted('customer_notes', ['id' => $noteId]);
        $this->assertDatabaseMissing('customer_tags', ['id' => $tagId]);
    }

    public function test_shop_a_cannot_access_shop_b_customers_or_nested_records(): void
    {
        [$shopA, $tokenA] = $this->makeShopOwner();
        [$shopB] = $this->makeShopOwner();
        $customerA = $this->createCustomer($tokenA, 'Shop A Customer');
        $profile = Customer::query()->create();
        $customerB = $this->createShopRelationship($shopB, $profile, 'Shop B Customer');
        $addressB = $customerB->addresses()->create([
            'shop_id' => $shopB->id,
            'recipient_name' => 'Shop B Customer',
            'address_line_1' => 'Shop B address',
        ])->id;
        $tagB = $customerB->tags()->create([
            'shop_id' => $shopB->id,
            'name' => 'Shop B tag',
        ])->id;
        $noteB = $customerB->notes()->create([
            'shop_id' => $shopB->id,
            'note' => 'Shop B private note',
        ])->id;

        $this->withToken($tokenA)->getJson("/api/v1/shop/customers/{$customerB}")->assertNotFound();
        $this->withToken($tokenA)->putJson("/api/v1/shop/customers/{$customerB}", [
            'name' => 'Tampered',
        ])->assertNotFound();
        $this->withToken($tokenA)->putJson("/api/v1/shop/customers/{$customerA}/addresses/{$addressB}", [
            'recipient_name' => 'Cross-shop tampering',
            'address_line_1' => 'No access',
        ])
            ->assertNotFound();
        $this->withToken($tokenA)->putJson("/api/v1/shop/customers/{$customerA}/tags/{$tagB}", [
            'name' => 'Tampered tag',
        ])->assertNotFound();
        $this->withToken($tokenA)->deleteJson("/api/v1/shop/customers/{$customerA}/notes/{$noteB}")
            ->assertNotFound();
        $this->withToken($tokenA)->getJson('/api/v1/shop/customers')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $customerA);

        $this->assertNotSame($shopA->id, $shopB->id);

        try {
            app(CustomerService::class)->recordCompletedOrder($customerB, '1.00', now());
            $this->fail('A shop must not update another shop customer metrics.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_customer_summary_and_segments_use_shop_specific_order_aggregates(): void
    {
        [$shop, $token] = $this->makeShopOwner();
        $newCustomer = $this->createCustomer($token, 'New Customer');
        $vipCustomer = $this->createCustomer($token, 'VIP Customer');
        $atRiskCustomer = $this->createCustomer($token, 'At Risk Customer');
        $service = app(CustomerService::class);
        $service->recordCompletedOrder(
            ShopCustomer::query()->findOrFail($vipCustomer),
            '100000.25',
            now()->subDays(5),
        );
        $service->recordCompletedOrder(
            ShopCustomer::query()->findOrFail($vipCustomer),
            '50.10',
            now()->subDays(1),
        );
        $service->recordCompletedOrder(
            ShopCustomer::query()->findOrFail($atRiskCustomer),
            '250.00',
            now()->subDays(120),
        );

        $this->withToken($token)->getJson('/api/v1/shop/customers?segment=vip')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $vipCustomer)
            ->assertJsonPath('data.0.total_spending', '100050.35')
            ->assertJsonPath('data.0.segment', 'vip');
        $this->withToken($token)->getJson('/api/v1/shop/customers?segment=at_risk')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $atRiskCustomer);
        $this->withToken($token)->getJson('/api/v1/shop/customers?segment=new')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $newCustomer);
        $this->withToken($token)->getJson('/api/v1/shop/customers/summary')
            ->assertOk()
            ->assertJsonPath('data.customers_count', 3)
            ->assertJsonPath('data.total_orders', 3)
            ->assertJsonPath('data.total_spending', '100300.35');

        $this->assertDatabaseHas('shop_customers', [
            'shop_id' => $shop->id,
            'id' => $vipCustomer,
            'total_spending' => '100050.35',
        ]);
    }

    public function test_staff_without_customer_management_permission_cannot_mutate_crm_records(): void
    {
        [$shop, $token, $owner] = $this->makeShopOwner();
        $customerId = $this->createCustomer(
            $token,
            'Staff Test Customer',
        );
        $staff = User::factory()->create();
        $shop->members()->create([
            'user_id' => $staff->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::create([
            'user_id' => $staff->id,
            'role_id' => Role::query()->where('slug', 'cashier')->value('id'),
            'shop_id' => $shop->id,
        ]);
        $this->assertFalse($staff->fresh()->hasPermission('customers.manage', $shop));

        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();
        $this->withToken($staff->createToken('test', ['api'])->plainTextToken)
            ->getJson("/api/v1/shop/customers/{$customerId}")
            ->assertOk();
        $this->withToken($staff->createToken('test', ['api'])->plainTextToken)
            ->putJson("/api/v1/shop/customers/{$customerId}", ['name' => 'No permission'])
            ->assertForbidden();
    }

    public function test_customer_write_rejects_tenant_and_order_aggregate_spoofing(): void
    {
        [$shop, $token] = $this->makeShopOwner();
        $this->withToken($token)->postJson('/api/v1/shop/customers', [
            'shop_id' => Shop::factory()->create()->id,
            'name' => 'Spoofed Customer',
            'total_orders' => 999,
            'total_spending' => '999999.00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['shop_id', 'total_orders', 'total_spending']);

        $this->assertDatabaseCount('shop_customers', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertSame($shop->id, $shop->fresh()->id);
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
        $businessPlan = SubscriptionPlan::query()->where('slug', 'business')->firstOrFail();
        $shop->subscriptions()->create([
            'subscription_plan_id' => $businessPlan->id,
            'status' => 'active',
            'starts_at' => now(),
        ]);

        return [$shop, $owner->createToken('test', ['api'])->plainTextToken, $owner];
    }

    private function createCustomer(string $token, string $name): int
    {
        return $this->withToken($token)->postJson('/api/v1/shop/customers', [
            'name' => $name,
        ])->assertCreated()->json('data.customer.id');
    }

    private function createShopRelationship(Shop $shop, Customer $profile, string $name): ShopCustomer
    {
        return ShopCustomer::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $profile->id,
            'customer_code' => 'C-'.str()->upper(str()->random(10)),
            'name' => $name,
            'status' => 'active',
            'total_orders' => 0,
            'total_spending' => '0.00',
        ]);
    }
}
