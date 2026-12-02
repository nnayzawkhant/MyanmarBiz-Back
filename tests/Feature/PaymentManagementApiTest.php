<?php

namespace Tests\Feature;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\ShopDomain;
use App\Models\ShopSetting;
use App\Models\StoredFile;
use App\Models\User;
use App\Models\UserRole;
use App\Services\File\FileService;
use App\Services\Payment\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentManagementApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenancy.platform_domain' => 'myanmarbiz.com',
            'tenancy.allow_localhost_single_shop' => false,
            'file-management.private_disk' => 'local',
        ]);
        Storage::fake('local');
        $this->seed();
    }

    public function test_customer_can_submit_private_proof_and_shop_can_verify_it(): void
    {
        [$shop, $host, $owner, $ownerToken] = $this->makeShopOwner();
        [$customer, $shopCustomer] = $this->makeCustomer($shop);
        $order = $this->makeOrder($shop, $shopCustomer);
        $payment = $this->makePayment($order);
        $customerToken = $customer->createToken('payments', ['api'])->plainTextToken;

        $response = $this->withToken($customerToken)
            ->postJson("http://{$host}/api/v1/orders/{$order->id}/payment-proof", [
                'file' => UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4 payment receipt'),
                'transaction_reference' => 'TXN-34920',
                'note' => 'Payment sent from mobile app.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.payment.status', 'submitted')
            ->assertJsonPath('data.payment.requires_proof', true)
            ->assertJsonPath('data.payment.can_submit_proof', true)
            ->assertJsonPath('data.payment.method_label', 'KBZPay')
            ->assertJsonPath('data.payment.instructions', 'Use the shop-configured payment account.')
            ->assertJsonPath('data.payment.amount', '1250.00')
            ->assertJsonPath('data.payment.proofs.0.transaction_reference', 'TXN-34920')
            ->assertJsonPath('data.payment.proofs.0.file.visibility', 'private');

        $fileId = $response->json('data.payment.proofs.0.file.id');
        $file = StoredFile::query()->findOrFail($fileId);
        $this->assertSame($shop->id, $file->shop_id);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'payment_status' => 'submitted']);
        $this->withToken($customerToken)
            ->get("http://{$host}/api/v1/files/{$fileId}")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)
            ->get("http://{$host}/api/v1/shop/payments/{$payment->id}/proof")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->withToken($ownerToken)
            ->postJson("http://{$host}/api/v1/shop/payments/{$payment->id}/verify", [
                'note' => 'Reference confirmed.',
            ])
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'verified');

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'payment_status' => 'verified']);
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'verified',
            'verified_by' => $owner->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'shop_id' => $shop->id,
            'action' => 'payment.verified',
            'entity_type' => Payment::class,
            'entity_id' => $payment->id,
            'user_id' => $owner->id,
        ]);
        $this->assertSame('submitted', AuditLog::query()
            ->where('entity_type', Payment::class)
            ->where('entity_id', $payment->id)
            ->firstOrFail()
            ->old_values['status']);

        $this->app['auth']->forgetGuards();
        app(PaymentService::class)->markPaid($payment->refresh(), $owner, 'verified_payment');
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'paid']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'payment_status' => 'paid']);
    }

    public function test_customer_cannot_spoof_payment_status_or_access_another_customer_payment(): void
    {
        [$shop, $host] = $this->makeShopOwner();
        [$customer] = $this->makeCustomer($shop);
        [, $otherProfile] = $this->makeCustomer($shop);
        $order = $this->makeOrder($shop, $otherProfile);
        $payment = $this->makePayment($order);
        $token = $customer->createToken('payments', ['api'])->plainTextToken;

        $this->withToken($token)->getJson("http://{$host}/api/v1/payments/{$payment->id}")->assertNotFound();
        $this->withToken($token)->getJson("http://{$host}/api/v1/payments")->assertOk()->assertJsonPath('meta.total', 0);
        $this->withToken($token)
            ->postJson("http://{$host}/api/v1/orders/{$order->id}/payment-proof", [
                'file' => UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4'),
                'payment_status' => 'paid',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_status']);

        $this->assertDatabaseMissing('payments', ['id' => $payment->id, 'status' => 'paid']);
    }

    public function test_shop_payment_actions_are_tenant_isolated_and_rejection_is_audited(): void
    {
        [$shopA, $hostA, $ownerA, $tokenA] = $this->makeShopOwner();
        [$shopB, $hostB, , $tokenB] = $this->makeShopOwner();
        [, $customerA] = $this->makeCustomer($shopA);
        [, $customerB] = $this->makeCustomer($shopB);
        $paymentA = $this->makePayment($this->makeOrder($shopA, $customerA));
        $paymentB = $this->makePayment($this->makeOrder($shopB, $customerB));
        $this->makeProof($paymentB);

        $this->withToken($tokenA)
            ->get("http://{$hostA}/api/v1/shop/payments/{$paymentB->id}/proof")
            ->assertNotFound();
        $this->withToken($tokenA)
            ->postJson("http://{$hostA}/api/v1/shop/payments/{$paymentB->id}/verify")
            ->assertNotFound();
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenB)
            ->postJson("http://{$hostB}/api/v1/shop/payments/{$paymentB->id}/reject", [
                'reason' => 'Transaction reference could not be confirmed.',
            ])
            ->assertOk()
            ->assertJsonPath('data.payment.status', 'rejected')
            ->assertJsonPath('data.payment.shop_note', 'Transaction reference could not be confirmed.');

        $this->assertDatabaseHas('payments', ['id' => $paymentB->id, 'status' => 'rejected']);
        $this->assertDatabaseHas('audit_logs', [
            'shop_id' => $shopB->id,
            'action' => 'payment.rejected',
            'entity_id' => $paymentB->id,
            'user_id' => $shopB->owner_id,
        ]);
        $this->assertNotSame($ownerA->id, $shopB->owner_id);
    }

    public function test_customer_can_only_see_their_own_payments_and_customer_cannot_change_payment_status(): void
    {
        [$shop] = $this->makeShopOwner();
        [$customer, $shopCustomer] = $this->makeCustomer($shop);
        $order = $this->makeOrder($shop, $shopCustomer);
        $payment = $this->makePayment($order);
        $token = $customer->createToken('payments', ['api'])->plainTextToken;

        $this->withToken($token)
            ->getJson("http://payments-{$shop->id}.myanmarbiz.com/api/v1/payments?order_id={$order->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $payment->id)
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.requires_proof', true);

        $this->withToken($token)
            ->postJson("http://payments-{$shop->id}.myanmarbiz.com/api/v1/orders/{$order->id}/payment-proof", [
                'file' => UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4'),
                'status' => 'paid',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'pending']);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    public function test_customer_cannot_submit_proof_when_payment_method_does_not_require_it(): void
    {
        [$shop, $host] = $this->makeShopOwner();
        [$customer, $shopCustomer] = $this->makeCustomer($shop);
        $order = $this->makeOrder($shop, $shopCustomer, 'cash_on_delivery');
        $payment = $this->makePayment($order);
        $token = $customer->createToken('payments', ['api'])->plainTextToken;

        $this->withToken($token)
            ->postJson("http://{$host}/api/v1/orders/{$order->id}/payment-proof", [
                'file' => UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment']);

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'pending']);
        $this->assertDatabaseCount('payment_proofs', 0);
    }

    public function test_customer_payment_reads_are_scoped_to_the_current_shop(): void
    {
        [$shopA, $hostA] = $this->makeShopOwner();
        [$shopB, $hostB] = $this->makeShopOwner();
        [$customer, $profileA] = $this->makeCustomer($shopA);
        $profileB = ShopCustomer::query()->create([
            'shop_id' => $shopB->id,
            'customer_id' => $profileA->customer_id,
            'customer_code' => 'CUS-'.strtoupper(str()->random(8)),
            'name' => $customer->name,
            'email' => $customer->email,
            'status' => 'active',
        ]);
        $paymentA = $this->makePayment($this->makeOrder($shopA, $profileA));
        $paymentB = $this->makePayment($this->makeOrder($shopB, $profileB));
        $token = $customer->createToken('payments', ['api'])->plainTextToken;

        $this->withToken($token)
            ->getJson("http://{$hostA}/api/v1/payments?order_id={$paymentB->order_id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->withToken($token)
            ->getJson("http://{$hostA}/api/v1/payments/{$paymentB->id}")
            ->assertNotFound();
        $this->withToken($token)
            ->getJson("http://{$hostB}/api/v1/payments?order_id={$paymentB->order_id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $paymentB->id);

        $this->assertNotSame($paymentA->shop_id, $paymentB->shop_id);
    }

    private function makeShopOwner(): array
    {
        $shop = Shop::factory()->active()->create();
        $owner = User::factory()->create();
        $shop->update(['owner_id' => $owner->id]);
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
        $host = 'payments-'.$shop->id.'.myanmarbiz.com';
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => $host,
            'type' => 'subdomain',
        ]);
        ShopSetting::query()->create([
            'shop_id' => $shop->id,
            'key' => 'checkout.payment_options',
            'value' => json_encode([[
                'code' => 'kbzpay',
                'label' => 'KBZPay',
                'requires_proof' => true,
                'instructions' => 'Use the shop-configured payment account.',
            ]], JSON_THROW_ON_ERROR),
            'type' => 'json',
        ]);

        return [$shop, $host, $owner, $owner->createToken('shop', ['api'])->plainTextToken];
    }

    private function makeCustomer(Shop $shop): array
    {
        $user = User::factory()->create();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => Role::query()->where('slug', 'customer')->value('id'),
            'shop_id' => null,
        ]);
        $customer = Customer::query()->create(['user_id' => $user->id]);
        $profile = ShopCustomer::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $customer->id,
            'customer_code' => 'CUS-'.strtoupper(str()->random(8)),
            'name' => $user->name,
            'email' => $user->email,
            'status' => 'active',
        ]);

        return [$user, $profile];
    }

    private function makeOrder(Shop $shop, ShopCustomer $shopCustomer, string $paymentMethod = 'kbzpay'): Order
    {
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'track_inventory' => false,
        ]);
        $order = Order::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $shopCustomer->customer_id,
            'shop_customer_id' => $shopCustomer->id,
            'order_number' => 'PAY-'.strtoupper(str()->random(10)),
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => $paymentMethod,
            'currency' => $shop->currency,
            'subtotal' => '1250.00',
            'discount_total' => '0.00',
            'shipping_fee' => '0.00',
            'tax_total' => '0.00',
            'total' => '1250.00',
            'shipping_address' => ['address_line_1' => 'Main Road'],
            'customer_name' => $shopCustomer->name,
            'customer_email' => $shopCustomer->email,
            'placed_at' => now(),
        ]);
        $order->items()->create([
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => '1.000',
            'unit_price' => '1250.00',
            'discount' => '0.00',
            'subtotal' => '1250.00',
        ]);

        return $order;
    }

    private function makePayment(Order $order): Payment
    {
        return Payment::query()->create([
            'shop_id' => $order->shop_id,
            'order_id' => $order->id,
            'customer_id' => $order->customer_id,
            'method' => $order->payment_method,
            'status' => 'pending',
            'currency' => $order->currency,
            'amount' => $order->total,
        ]);
    }

    private function makeProof(Payment $payment): void
    {
        $customer = $payment->customer->user;
        $file = app(FileService::class)->store(
            UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4 payment proof'),
            FileCategory::PaymentProof,
            FileVisibility::Private,
            $payment->order->shop,
            $customer,
        );
        $payment->proofs()->create([
            'shop_id' => $payment->shop_id,
            'file_id' => $file->id,
            'uploaded_by' => $customer->id,
        ]);
        $payment->update(['status' => 'submitted']);
    }
}
