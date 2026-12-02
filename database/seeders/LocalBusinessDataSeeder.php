<?php

namespace Database\Seeders;

use App\Enums\InventoryTransactionType;
use App\Enums\ShopMemberStatus;
use App\Models\CustomerAddress;
use App\Models\CustomerNote;
use App\Models\CustomerTag;
use App\Models\Discount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\PosCashMovement;
use App\Models\PosPayment;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSession;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\ShopDomain;
use App\Models\ShopMember;
use App\Models\ShopSetting;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LocalBusinessDataSeeder extends Seeder
{
    private const DEMO_PASSWORD = 'password';

    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The local business demo seeder can only run when APP_ENV=local.');
        }

        DB::transaction(function (): void {
            $shop = Shop::query()->where('slug', 'local-demo-shop')->firstOrFail();
            $owner = User::query()->where('email', 'demo-owner@local.myanmarbiz.test')->firstOrFail();
            $cashier = $this->member($shop, 'Local Demo Cashier', 'demo-cashier@local.myanmarbiz.test', 'cashier');
            $this->member($shop, 'Local Demo Manager', 'demo-manager@local.myanmarbiz.test', 'shop-manager');
            $this->member($shop, 'Local Demo Staff', 'demo-staff@local.myanmarbiz.test', 'staff');

            $shop->forceFill([
                'phone' => '+959450000001',
                'email' => 'shop@local.myanmarbiz.test',
                'address' => 'No. 1, Demo Street',
                'city' => 'Yangon',
                'township' => 'Sanchaung',
                'state' => 'Yangon Region',
            ])->save();
            ShopDomain::query()->updateOrCreate(
                ['domain' => 'local-demo-shop.myanmarbiz.test'],
                [
                    'shop_id' => $shop->getKey(),
                    'type' => 'subdomain',
                    'is_primary' => true,
                    'status' => 'active',
                    'verified_at' => now(),
                    'activated_at' => now(),
                ],
            );
            $this->seedShopSettings($shop);

            $this->activateBusinessPlan($shop);

            $customerUsers = [
                User::query()->where('email', 'demo-customer@local.myanmarbiz.test')->firstOrFail(),
                $this->demoUser('Local Demo Customer Two', 'demo-customer-2@local.myanmarbiz.test'),
            ];
            $shopCustomers = [];
            foreach ($customerUsers as $index => $user) {
                $user->customerProfile()->firstOrCreate();
                $this->assignRole($user, 'customer');
                $shopCustomer = ShopCustomer::query()->updateOrCreate(
                    ['shop_id' => $shop->getKey(), 'customer_id' => $user->customerProfile->getKey()],
                    [
                        'customer_code' => sprintf('DEMO-CUST-%03d', $index + 1),
                        'name' => $user->name,
                        'phone' => $user->phone ?? sprintf('+95945000000%d', $index + 2),
                        'email' => $user->email,
                        'address' => 'No. 10, Demo Street, Yangon',
                        'status' => 'active',
                        'total_orders' => 1,
                        'total_spending' => $index === 0 ? '12000.00' : '18000.00',
                        'last_order_at' => $index === 0 ? now()->subDays(2) : now()->subHours(3),
                    ],
                );
                $shopCustomers[] = $shopCustomer;

                CustomerAddress::query()->firstOrCreate(
                    ['shop_id' => $shop->getKey(), 'shop_customer_id' => $shopCustomer->getKey(), 'label' => 'home'],
                    [
                        'recipient_name' => $user->name,
                        'phone' => $shopCustomer->phone,
                        'address_line_1' => 'No. 10, Demo Street',
                        'city' => 'Yangon',
                        'township' => 'Sanchaung',
                        'state' => 'Yangon Region',
                        'country' => 'MM',
                        'is_default' => true,
                    ],
                );
                CustomerTag::query()->firstOrCreate(
                    ['shop_id' => $shop->getKey(), 'shop_customer_id' => $shopCustomer->getKey(), 'name' => $index === 0 ? 'Returning' : 'New'],
                    ['color' => $index === 0 ? '#16A34A' : '#2563EB'],
                );
                CustomerNote::query()->firstOrCreate(
                    [
                        'shop_id' => $shop->getKey(),
                        'shop_customer_id' => $shopCustomer->getKey(),
                        'note' => 'Local demo customer profile.',
                    ],
                    ['created_by' => $owner->getKey()],
                );
            }

            $products = Product::query()
                ->where('shop_id', $shop->getKey())
                ->whereIn('slug', ['cotton-tote-bag', 'woven-everyday-scarf', 'ceramic-coffee-mug', 'desk-organizer-tray'])
                ->orderBy('id')
                ->get()
                ->keyBy('slug');
            foreach ($products as $product) {
                $product->forceFill(['track_inventory' => true])->save();
                $inventory = Inventory::query()->firstOrCreate(
                    [
                        'shop_id' => $shop->getKey(),
                        'product_id' => $product->getKey(),
                        'product_variant_id' => null,
                    ],
                    ['quantity' => '20.000', 'reserved_quantity' => '0.000', 'reorder_level' => '3.000'],
                );
                InventoryTransaction::query()->firstOrCreate(
                    [
                        'shop_id' => $shop->getKey(),
                        'inventory_id' => $inventory->getKey(),
                        'type' => InventoryTransactionType::OpeningStock->value,
                        'reference_type' => 'local_demo_seed',
                        'reference_id' => $product->getKey(),
                    ],
                    [
                        'product_id' => $product->getKey(),
                        'quantity_before' => '0.000',
                        'quantity_change' => '20.000',
                        'quantity_after' => '20.000',
                        'reserved_quantity_before' => '0.000',
                        'reserved_quantity_change' => '0.000',
                        'reserved_quantity_after' => '0.000',
                        'reason' => 'Opening stock for the local demo catalog.',
                        'user_id' => $owner->getKey(),
                    ],
                );
            }

            $this->seedDiscount($shop);
            $this->seedOrders($shop, $owner, $shopCustomers, $products);
            $this->seedPos($shop, $cashier, $products->get('ceramic-coffee-mug'));
            $this->seedExpenses($shop, $owner);
        });

        $this->command?->info(
            'Local business demo data seeded. Accounts: demo-owner@local.myanmarbiz.test, '
            .'demo-manager@local.myanmarbiz.test, demo-cashier@local.myanmarbiz.test, '
            .'demo-staff@local.myanmarbiz.test, demo-customer@local.myanmarbiz.test, and '
            .'demo-customer-2@local.myanmarbiz.test (password: password). '
            .'The demo shop uses the Business plan with POS, CRM, and advanced reports enabled.',
        );
    }

    private function activateBusinessPlan(Shop $shop): void
    {
        $plan = SubscriptionPlan::query()->where('slug', 'business')->firstOrFail();
        $subscription = $shop->subscriptions()
            ->whereIn('status', ['trial', 'active', 'past_due', 'suspended'])
            ->latest('id')
            ->first();
        if (! $subscription) {
            $subscription = $shop->subscriptions()
                ->where('subscription_plan_id', $plan->getKey())
                ->latest('id')
                ->first();
        }
        $subscription ??= new Subscription(['shop_id' => $shop->getKey()]);
        $subscription->forceFill([
            'subscription_plan_id' => $plan->getKey(),
            'status' => 'active',
            'starts_at' => $subscription->starts_at ?? now()->startOfMonth(),
            'ends_at' => null,
            'next_billing_at' => now()->addMonth(),
            'cancelled_at' => null,
        ])->save();

        SubscriptionPayment::query()->firstOrCreate(
            ['shop_id' => $shop->getKey(), 'subscription_id' => $subscription->getKey()],
            [
                'amount' => $plan->price,
                'currency' => $plan->currency,
                'status' => 'paid',
                'method' => 'demo',
                'reference' => 'LOCAL-DEMO-SUBSCRIPTION',
                'metadata' => ['demo' => true],
                'paid_at' => $subscription->starts_at ?? now(),
            ],
        );
    }

    /**
     * @param  list<ShopCustomer>  $customers
     * @param  Collection<string, Product>  $products
     */
    private function seedOrders(Shop $shop, User $owner, array $customers, Collection $products): void
    {
        $orders = [
            [
                'number' => 'DEMO-ORDER-0001',
                'customer' => $customers[0],
                'product' => $products->get('cotton-tote-bag'),
                'status' => 'delivered',
                'payment_status' => 'paid',
                'payment_method' => 'cash_on_delivery',
                'placed_at' => now()->subDays(2),
            ],
            [
                'number' => 'DEMO-ORDER-0002',
                'customer' => $customers[1],
                'product' => $products->get('woven-everyday-scarf'),
                'status' => 'pending',
                'payment_status' => 'pending',
                'payment_method' => 'bank_transfer',
                'placed_at' => now()->subHours(3),
            ],
        ];

        foreach ($orders as $index => $attributes) {
            $product = $attributes['product'];
            $customer = $attributes['customer'];
            if (! $product) {
                continue;
            }
            $total = (string) $product->selling_price;
            $order = Order::query()->firstOrCreate(
                ['shop_id' => $shop->getKey(), 'order_number' => $attributes['number']],
                [
                    'customer_id' => $customer->customer_id,
                    'shop_customer_id' => $customer->getKey(),
                    'status' => $attributes['status'],
                    'payment_status' => $attributes['payment_status'],
                    'payment_method' => $attributes['payment_method'],
                    'currency' => $shop->currency,
                    'subtotal' => $total,
                    'discount_total' => '0.00',
                    'shipping_fee' => '0.00',
                    'tax_total' => '0.00',
                    'total' => $total,
                    'shipping_address' => [
                        'recipient_name' => $customer->name,
                        'phone' => $customer->phone,
                        'address_line_1' => 'No. 10, Demo Street',
                        'city' => 'Yangon',
                        'township' => 'Sanchaung',
                        'state' => 'Yangon Region',
                        'country' => 'Myanmar',
                    ],
                    'customer_name' => $customer->name,
                    'customer_phone' => $customer->phone,
                    'customer_email' => $customer->email,
                    'placed_at' => $attributes['placed_at'],
                ],
            );
            OrderItem::query()->firstOrCreate(
                ['shop_id' => $shop->getKey(), 'order_id' => $order->getKey(), 'product_id' => $product->getKey()],
                [
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'quantity' => '1.000',
                    'unit_price' => $total,
                    'cost_price' => $product->cost_price,
                    'discount' => '0.00',
                    'subtotal' => $total,
                ],
            );
            $this->seedStockMovement(
                $shop,
                $product,
                $owner,
                $attributes['status'] === 'delivered'
                    ? InventoryTransactionType::Sale
                    : InventoryTransactionType::Reservation,
                'order',
                (int) $order->getKey(),
                $attributes['status'] === 'delivered' ? '-1.000' : '0.000',
                $attributes['status'] === 'delivered' ? '0.000' : '1.000',
                'Local demo online order stock movement.',
            );
            OrderStatusHistory::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'order_id' => $order->getKey(),
                    'to_status' => $attributes['status'],
                    'source' => 'local_demo',
                ],
                [
                    'from_status' => null,
                    'note' => 'Seeded local demo order.',
                    'changed_by' => $owner->getKey(),
                ],
            );
            Payment::query()->firstOrCreate(
                ['shop_id' => $shop->getKey(), 'order_id' => $order->getKey()],
                [
                    'customer_id' => $customer->customer_id,
                    'method' => $attributes['payment_method'],
                    'status' => $attributes['payment_status'],
                    'currency' => $shop->currency,
                    'amount' => $total,
                    'transaction_reference' => $index === 0 ? 'LOCAL-DEMO-ORDER-PAYMENT-1' : null,
                    'paid_at' => $index === 0 ? $attributes['placed_at'] : null,
                ],
            );
        }
    }

    private function seedPos(Shop $shop, User $cashier, ?Product $product): void
    {
        $session = PosSession::query()->firstOrCreate(
            ['shop_id' => $shop->getKey(), 'user_id' => $cashier->getKey(), 'status' => 'open'],
            [
                'opening_cash' => '50000.00',
                'cash_in' => '0.00',
                'cash_out' => '0.00',
                'opened_at' => now()->startOfDay(),
            ],
        );

        $cashIn = $this->cashMovement($shop, $session, $cashier, 'cash_in', '10000.00', 'Local demo cash float');
        if ($cashIn) {
            $session->increment('cash_in', '10000.00');
        }
        $cashOut = $this->cashMovement($shop, $session, $cashier, 'cash_out', '2500.00', 'Local demo cash expense');
        if ($cashOut) {
            $session->increment('cash_out', '2500.00');
        }

        if (! $product) {
            return;
        }
        $amount = (string) $product->selling_price;
        $idempotencyHash = hash('sha256', 'local-demo-pos-sale-'.$session->getKey());
        $sale = PosSale::query()->firstOrCreate(
            [
                'shop_id' => $shop->getKey(),
                'cashier_id' => $cashier->getKey(),
                'idempotency_hash' => $idempotencyHash,
            ],
            [
                'pos_session_id' => $session->getKey(),
                'receipt_number' => 'DEMO-RECEIPT-0001',
                'status' => 'completed',
                'request_hash' => hash('sha256', 'local-demo-pos-sale-request'),
                'subtotal' => $amount,
                'discount_total' => '0.00',
                'total' => $amount,
                'currency' => $shop->currency,
                'customer_name' => 'Walk-in Demo Customer',
                'sold_at' => now()->subHour(),
            ],
        );
        $createdSale = $sale->wasRecentlyCreated;
        PosSaleItem::query()->firstOrCreate(
            ['shop_id' => $shop->getKey(), 'pos_sale_id' => $sale->getKey(), 'product_id' => $product->getKey()],
            [
                'product_name' => $product->name,
                'sku' => $product->sku,
                'quantity' => '1.000',
                'unit_price' => $amount,
                'cost_price' => $product->cost_price,
                'discount' => '0.00',
                'subtotal' => $amount,
            ],
        );
        PosPayment::query()->firstOrCreate(
            ['shop_id' => $shop->getKey(), 'pos_sale_id' => $sale->getKey(), 'kind' => 'payment', 'method' => 'cash'],
            ['amount' => $amount, 'recorded_by' => $cashier->getKey(), 'recorded_at' => now()->subHour()],
        );
        if ($createdSale) {
            $session->increment('cash_sales', $amount);
            $session->increment('receipt_sequence');
        }
        $this->seedStockMovement(
            $shop,
            $product,
            $cashier,
            InventoryTransactionType::Sale,
            'pos_sale',
            (int) $sale->getKey(),
            '-1.000',
            '0.000',
            'Local demo POS sale stock movement.',
        );
    }

    private function seedStockMovement(
        Shop $shop,
        Product $product,
        User $actor,
        InventoryTransactionType $type,
        string $referenceType,
        int $referenceId,
        string $quantityChange,
        string $reservedQuantityChange,
        string $reason,
    ): void {
        $inventory = Inventory::query()
            ->where('shop_id', $shop->getKey())
            ->where('product_id', $product->getKey())
            ->whereNull('product_variant_id')
            ->firstOrFail();
        $quantityBefore = (int) round((float) $inventory->quantity * 1000);
        $reservedBefore = (int) round((float) $inventory->reserved_quantity * 1000);
        $quantityChangeUnits = (int) round((float) $quantityChange * 1000);
        $reservedChangeUnits = (int) round((float) $reservedQuantityChange * 1000);
        $transaction = InventoryTransaction::query()->firstOrCreate(
            [
                'shop_id' => $shop->getKey(),
                'inventory_id' => $inventory->getKey(),
                'type' => $type->value,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
            ],
            [
                'product_id' => $product->getKey(),
                'quantity_before' => number_format($quantityBefore / 1000, 3, '.', ''),
                'quantity_change' => $quantityChange,
                'quantity_after' => number_format(($quantityBefore + $quantityChangeUnits) / 1000, 3, '.', ''),
                'reserved_quantity_before' => number_format($reservedBefore / 1000, 3, '.', ''),
                'reserved_quantity_change' => $reservedQuantityChange,
                'reserved_quantity_after' => number_format(($reservedBefore + $reservedChangeUnits) / 1000, 3, '.', ''),
                'reason' => $reason,
                'user_id' => $actor->getKey(),
            ],
        );
        if ($transaction->wasRecentlyCreated) {
            $inventory->forceFill([
                'quantity' => number_format(($quantityBefore + $quantityChangeUnits) / 1000, 3, '.', ''),
                'reserved_quantity' => number_format(($reservedBefore + $reservedChangeUnits) / 1000, 3, '.', ''),
            ])->save();
        }
    }

    private function cashMovement(
        Shop $shop,
        PosSession $session,
        User $cashier,
        string $direction,
        string $amount,
        string $reason,
    ): bool {
        $hash = hash('sha256', sprintf('local-demo-%s-%d', $direction, $session->getKey()));
        $movement = PosCashMovement::query()->firstOrCreate(
            [
                'shop_id' => $shop->getKey(),
                'pos_session_id' => $session->getKey(),
                'recorded_by' => $cashier->getKey(),
                'idempotency_hash' => $hash,
            ],
            [
                'direction' => $direction,
                'amount' => $amount,
                'reason' => $reason,
                'request_hash' => hash('sha256', "{$direction}|{$amount}|{$reason}"),
                'recorded_at' => now(),
            ],
        );

        return $movement->wasRecentlyCreated;
    }

    private function seedDiscount(Shop $shop): void
    {
        $offers = [
            [
                'name' => 'Demo 10% off',
                'code' => 'DEMO10',
                'type' => 'percentage',
                'value' => '10.00',
                'minimum_order_amount' => '10000.00',
                'minimum_subtotal' => '10000.00',
                'maximum_discount_amount' => '5000.00',
                'maximum_discount' => '5000.00',
                'usage_limit' => 100,
                'customer_limit' => 1,
                'per_customer_limit' => 1,
            ],
            [
                'name' => 'Demo MMK 500 off',
                'code' => 'DEMO500',
                'type' => 'fixed',
                'value' => '500.00',
                'minimum_order_amount' => '5000.00',
                'minimum_subtotal' => '5000.00',
                'maximum_discount_amount' => null,
                'maximum_discount' => null,
                'usage_limit' => 50,
                'customer_limit' => 1,
                'per_customer_limit' => 1,
            ],
            [
                'name' => 'Demo 15% promotion',
                'code' => 'DEMO15',
                'type' => 'percentage',
                'value' => '15.00',
                'minimum_order_amount' => '20000.00',
                'minimum_subtotal' => '20000.00',
                'maximum_discount_amount' => '10000.00',
                'maximum_discount' => '10000.00',
                'usage_limit' => 25,
                'customer_limit' => 1,
                'per_customer_limit' => 1,
            ],
        ];

        foreach ($offers as $offer) {
            $code = $offer['code'];
            $startsAt = now()->subDay();
            $endsAt = now()->addDays(30);
            Discount::query()->updateOrCreate(
                ['shop_id' => $shop->getKey(), 'code' => $code],
                [
                    ...$offer,
                    'start_at' => $startsAt,
                    'starts_at' => $startsAt,
                    'end_at' => $endsAt,
                    'ends_at' => $endsAt,
                    'status' => 'active',
                ],
            );
        }
    }

    private function seedShopSettings(Shop $shop): void
    {
        ShopSetting::query()->updateOrCreate(
            ['shop_id' => $shop->getKey(), 'key' => 'checkout.payment_options'],
            [
                'type' => 'json',
                'value' => json_encode([
                    [
                        'code' => 'cash_on_delivery',
                        'label' => 'Cash on delivery',
                        'requires_proof' => false,
                    ],
                    [
                        'code' => 'bank_transfer',
                        'label' => 'Bank transfer',
                        'requires_proof' => true,
                        'instructions' => 'Use the demo bank transfer reference LOCAL-DEMO and upload proof.',
                    ],
                ], JSON_THROW_ON_ERROR),
            ],
        );
    }

    private function seedExpenses(Shop $shop, User $owner): void
    {
        $category = ExpenseCategory::query()->firstOrCreate(
            ['shop_id' => $shop->getKey(), 'slug' => 'supplies'],
            ['name' => 'Supplies'],
        );
        Expense::query()->firstOrCreate(
            [
                'shop_id' => $shop->getKey(),
                'title' => 'Local demo packaging supplies',
            ],
            [
                'category_id' => $category->getKey(),
                'amount' => '15000.00',
                'expense_date' => now()->startOfMonth()->toDateString(),
                'payment_method' => 'cash',
                'description' => 'Sample expense for the local demo shop.',
                'created_by' => $owner->getKey(),
            ],
        );
    }

    private function member(Shop $shop, string $name, string $email, string $roleSlug): User
    {
        $user = $this->demoUser($name, $email);
        ShopMember::query()->updateOrCreate(
            ['shop_id' => $shop->getKey(), 'user_id' => $user->getKey()],
            ['status' => ShopMemberStatus::Active, 'joined_at' => now()],
        );
        $this->assignRole($user, $roleSlug, $shop->getKey());

        return $user;
    }

    private function demoUser(string $name, string $email): User
    {
        return User::query()->updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => self::DEMO_PASSWORD, 'status' => 'active'],
        );
    }

    private function assignRole(User $user, string $roleSlug, ?int $shopId = null): void
    {
        $role = Role::query()->where('slug', $roleSlug)->firstOrFail();
        $user->roleAssignments()->firstOrCreate([
            'role_id' => $role->getKey(),
            'shop_id' => $shopId,
        ]);
    }
}
