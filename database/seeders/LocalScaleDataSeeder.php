<?php

namespace Database\Seeders;

use App\Enums\InventoryTransactionType;
use App\Enums\OrderStatus;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerNote;
use App\Models\CustomerTag;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\PosPayment;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSession;
use App\Models\Product;
use App\Models\ProductBundle;
use App\Models\ProductBundleItem;
use App\Models\ProductReview;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LocalScaleDataSeeder extends Seeder
{
    private const PRODUCT_COUNT = 25;

    private const CUSTOMER_COUNT = 10;

    private const ORDER_COUNT = 15;

    private const POS_SALE_COUNT = 15;

    private const EXPENSE_COUNT = 10;

    private const BUNDLE_COUNT = 5;

    private const STOREFRONT_EXTRA_COUNT = 10;

    private const CATEGORIES = [
        ['slug' => 'scale-groceries', 'name' => 'Groceries'],
        ['slug' => 'scale-beverages', 'name' => 'Beverages'],
        ['slug' => 'scale-household', 'name' => 'Household'],
        ['slug' => 'scale-personal-care', 'name' => 'Personal Care'],
        ['slug' => 'scale-stationery', 'name' => 'Stationery'],
        ['slug' => 'scale-electronics', 'name' => 'Electronics'],
        ['slug' => 'scale-clothing', 'name' => 'Clothing'],
        ['slug' => 'scale-home-goods', 'name' => 'Home Goods'],
    ];

    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The local scale demo seeder can only run when APP_ENV=local.');
        }

        DB::transaction(function (): void {
            $shop = Shop::query()->where('slug', 'local-demo-shop')->firstOrFail();
            $owner = User::query()->where('email', 'demo-owner@local.myanmarbiz.test')->firstOrFail();
            $cashier = User::query()->where('email', 'demo-cashier@local.myanmarbiz.test')->firstOrFail();

            $categories = $this->seedCategories($shop);
            $products = $this->seedProducts($shop, $owner, $categories);
            $customers = $this->seedCustomers($shop, $owner);
            $session = $this->seedPosSession($shop, $cashier);

            $this->seedOrders($shop, $owner, $customers, $products);
            $this->seedPosSales($shop, $cashier, $session, $customers, $products);
            $this->seedExpenses($shop, $owner);
            $this->seedStorefrontExtras($shop, $customers, $products);
        });

        $this->command?->info(
            'Local scale demo data seeded: '.self::PRODUCT_COUNT.' products, '
            .self::CUSTOMER_COUNT.' customers, '.self::ORDER_COUNT.' online orders, '
            .self::POS_SALE_COUNT.' POS sales, '.self::EXPENSE_COUNT.' expenses, '
            .self::BUNDLE_COUNT.' bundles, and '.self::STOREFRONT_EXTRA_COUNT.' storefront extras.',
        );
    }

    /**
     * @return list<Category>
     */
    private function seedCategories(Shop $shop): array
    {
        $categories = [];
        foreach (self::CATEGORIES as $index => $attributes) {
            $categories[] = Category::query()->updateOrCreate(
                ['shop_id' => $shop->getKey(), 'slug' => $attributes['slug']],
                [
                    'name' => $attributes['name'],
                    'description' => 'Sample '.$attributes['name'].' products for local development.',
                    'status' => 'active',
                    'sort_order' => $index + 3,
                ],
            );
        }

        return $categories;
    }

    /**
     * @param  list<Category>  $categories
     * @return Collection<int, Product>
     */
    private function seedProducts(Shop $shop, User $owner, array $categories): Collection
    {
        $products = collect();
        for ($number = 1; $number <= self::PRODUCT_COUNT; $number++) {
            $category = $categories[($number - 1) % count($categories)];
            $cost = 1000 + (($number * 137) % 50000);
            $sellingPrice = $cost + 1000 + (($number * 83) % 15000);
            $product = Product::query()->updateOrCreate(
                ['shop_id' => $shop->getKey(), 'sku' => sprintf('SCALE-SKU-%05d', $number)],
                [
                    'category_id' => $category->getKey(),
                    'name' => sprintf('%s Sample Product %04d', $category->name, $number),
                    'slug' => sprintf('scale-product-%04d', $number),
                    'barcode' => sprintf('8991000%06d', $number),
                    'description' => 'A realistic sample catalog item for local testing and demonstration.',
                    'short_description' => sprintf('Sample item %04d in %s.', $number, $category->name),
                    'cost_price' => number_format($cost, 2, '.', ''),
                    'selling_price' => number_format($sellingPrice, 2, '.', ''),
                    'compare_price' => number_format($sellingPrice + 2500, 2, '.', ''),
                    'status' => 'active',
                    'is_featured' => $number % 10 === 0,
                    'track_inventory' => true,
                    'allow_backorder' => false,
                    'weight' => number_format(0.1 + (($number % 25) / 10), 3, '.', ''),
                    'unit' => $number % 4 === 0 ? 'pack' : 'piece',
                    'metadata' => ['seed_group' => 'local-scale', 'sample_number' => $number],
                ],
            );
            $products->push($product);

            $inventory = Inventory::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'product_id' => $product->getKey(),
                    'product_variant_id' => null,
                ],
                [
                    'quantity' => '100.000',
                    'reserved_quantity' => '0.000',
                    'reorder_level' => '10.000',
                ],
            );
            $this->recordInventoryMovement(
                $shop,
                $product,
                $inventory,
                $owner,
                InventoryTransactionType::OpeningStock,
                'local_scale_seed',
                (int) $product->getKey(),
                '100.000',
                '0.000',
                'Opening stock for the local scale demo catalog.',
            );
        }

        return $products;
    }

    /**
     * @return Collection<int, ShopCustomer>
     */
    private function seedCustomers(Shop $shop, User $owner): Collection
    {
        $customers = collect();
        for ($number = 1; $number <= self::CUSTOMER_COUNT; $number++) {
            $code = sprintf('SCALE-CUST-%04d', $number);
            $shopCustomer = ShopCustomer::query()->where('shop_id', $shop->getKey())
                ->where('customer_code', $code)->first();

            if (! $shopCustomer) {
                $customer = Customer::query()->create();
                $name = sprintf('Demo Customer %04d', $number);
                $shopCustomer = ShopCustomer::query()->create([
                    'shop_id' => $shop->getKey(),
                    'customer_id' => $customer->getKey(),
                    'customer_code' => $code,
                    'name' => $name,
                    'phone' => sprintf('+95978%07d', $number),
                    'email' => sprintf('scale-customer-%04d@local.myanmarbiz.test', $number),
                    'address' => sprintf('No. %d, Sample Street, Yangon', $number),
                    'status' => 'active',
                ]);
            }

            CustomerAddress::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'shop_customer_id' => $shopCustomer->getKey(),
                    'label' => 'home',
                ],
                [
                    'recipient_name' => $shopCustomer->name,
                    'phone' => $shopCustomer->phone,
                    'address_line_1' => sprintf('No. %d, Sample Street', $number),
                    'city' => 'Yangon',
                    'township' => ['Sanchaung', 'Kamayut', 'Hlaing', 'Bahan'][$number % 4],
                    'state' => 'Yangon Region',
                    'postal_code' => sprintf('%05d', 11000 + $number),
                    'country' => 'MM',
                    'is_default' => true,
                ],
            );
            CustomerTag::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'shop_customer_id' => $shopCustomer->getKey(),
                    'name' => 'Local Demo',
                ],
                ['color' => '#2563EB'],
            );
            CustomerNote::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'shop_customer_id' => $shopCustomer->getKey(),
                    'note' => 'Sample CRM note for local development.',
                ],
                ['created_by' => $owner->getKey()],
            );

            $customers->push($shopCustomer);
        }

        return $customers;
    }

    private function seedPosSession(Shop $shop, User $cashier): PosSession
    {
        return PosSession::query()->firstOrCreate(
            ['shop_id' => $shop->getKey(), 'user_id' => $cashier->getKey(), 'status' => 'open'],
            [
                'opening_cash' => '50000.00',
                'cash_in' => '0.00',
                'cash_out' => '0.00',
                'cash_sales' => '0.00',
                'other_payments' => '0.00',
                'refunds' => '0.00',
                'opened_at' => now()->startOfDay(),
            ],
        );
    }

    /**
     * @param  Collection<int, ShopCustomer>  $customers
     * @param  Collection<int, Product>  $products
     */
    private function seedOrders(Shop $shop, User $owner, Collection $customers, Collection $products): void
    {
        for ($number = 1; $number <= self::ORDER_COUNT; $number++) {
            $customer = $customers[($number - 1) % $customers->count()];
            $product = $products[($number * 7 - 1) % $products->count()];
            $quantity = 1 + ($number % 3);
            $subtotal = (int) $product->selling_price * $quantity;
            $shippingFee = $number % 4 === 0 ? 0 : 1500;
            $total = $subtotal + $shippingFee;
            $status = $this->orderStatus($number);
            $paymentStatus = in_array($status, [OrderStatus::Delivered, OrderStatus::Completed], true)
                ? 'paid'
                : 'pending';
            $placedAt = now()->subDays($number % 90)->subMinutes($number % 60);
            $order = Order::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'order_number' => sprintf('SCALE-ORDER-%05d', $number),
                ],
                [
                    'customer_id' => $customer->customer_id,
                    'shop_customer_id' => $customer->getKey(),
                    'status' => $status,
                    'payment_status' => $paymentStatus,
                    'payment_method' => $number % 2 === 0 ? 'cash_on_delivery' : 'bank_transfer',
                    'currency' => $shop->currency,
                    'subtotal' => number_format($subtotal, 2, '.', ''),
                    'discount_total' => '0.00',
                    'shipping_fee' => number_format($shippingFee, 2, '.', ''),
                    'tax_total' => '0.00',
                    'total' => number_format($total, 2, '.', ''),
                    'shipping_address' => [
                        'recipient_name' => $customer->name,
                        'phone' => $customer->phone,
                        'address_line_1' => $customer->address,
                        'city' => 'Yangon',
                        'township' => ['Sanchaung', 'Kamayut', 'Hlaing', 'Bahan'][$number % 4],
                        'state' => 'Yangon Region',
                        'country' => 'Myanmar',
                    ],
                    'customer_name' => $customer->name,
                    'customer_phone' => $customer->phone,
                    'customer_email' => $customer->email,
                    'customer_note' => $number % 5 === 0 ? 'Please call before delivery.' : null,
                    'placed_at' => $placedAt,
                ],
            );

            OrderItem::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'order_id' => $order->getKey(),
                    'product_id' => $product->getKey(),
                ],
                [
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'quantity' => number_format($quantity, 3, '.', ''),
                    'unit_price' => $product->selling_price,
                    'cost_price' => $product->cost_price,
                    'discount' => '0.00',
                    'subtotal' => number_format($subtotal, 2, '.', ''),
                ],
            );
            OrderStatusHistory::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'order_id' => $order->getKey(),
                    'to_status' => $status,
                    'source' => 'local_scale',
                ],
                [
                    'from_status' => null,
                    'note' => 'Seeded local scale demo order.',
                    'changed_by' => $owner->getKey(),
                ],
            );
            Payment::query()->firstOrCreate(
                ['shop_id' => $shop->getKey(), 'order_id' => $order->getKey()],
                [
                    'customer_id' => $customer->customer_id,
                    'method' => $order->payment_method,
                    'status' => $paymentStatus,
                    'currency' => $shop->currency,
                    'amount' => number_format($total, 2, '.', ''),
                    'transaction_reference' => $paymentStatus === 'paid' ? sprintf('SCALE-PAY-%05d', $number) : null,
                    'paid_at' => $paymentStatus === 'paid' ? $placedAt : null,
                ],
            );

            if (in_array($status, [OrderStatus::Delivered, OrderStatus::Completed], true)) {
                $this->seedProductMovement(
                    $shop,
                    $product,
                    $owner,
                    InventoryTransactionType::Sale,
                    'order',
                    (int) $order->getKey(),
                    -$quantity,
                    0,
                    'Stock sold through a local scale demo online order.',
                );
            } elseif (in_array($status, [OrderStatus::Pending, OrderStatus::Confirmed, OrderStatus::Processing], true)) {
                $this->seedProductMovement(
                    $shop,
                    $product,
                    $owner,
                    InventoryTransactionType::Reservation,
                    'order',
                    (int) $order->getKey(),
                    0,
                    $quantity,
                    'Stock reserved for a local scale demo online order.',
                );
            }
        }

        $this->refreshCustomerOrderSummaries($shop);
    }

    /**
     * @param  Collection<int, ShopCustomer>  $customers
     * @param  Collection<int, Product>  $products
     */
    private function seedPosSales(
        Shop $shop,
        User $cashier,
        PosSession $session,
        Collection $customers,
        Collection $products,
    ): void {
        for ($number = 1; $number <= self::POS_SALE_COUNT; $number++) {
            $customer = $customers[($number * 3 - 1) % $customers->count()];
            $product = $products[($number * 11 - 1) % $products->count()];
            $quantity = 1 + ($number % 2);
            $subtotal = (int) $product->selling_price * $quantity;
            $idempotencyHash = hash('sha256', sprintf('local-scale-pos-sale-%05d', $number));
            $soldAt = now()->subDays($number % 90)->subMinutes($number % 60);
            $sale = PosSale::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'cashier_id' => $cashier->getKey(),
                    'idempotency_hash' => $idempotencyHash,
                ],
                [
                    'pos_session_id' => $session->getKey(),
                    'customer_id' => $customer->customer_id,
                    'shop_customer_id' => $customer->getKey(),
                    'receipt_number' => sprintf('SCALE-RECEIPT-%05d', $number),
                    'status' => 'completed',
                    'request_hash' => hash('sha256', sprintf('local-scale-pos-request-%05d', $number)),
                    'subtotal' => number_format($subtotal, 2, '.', ''),
                    'discount_total' => '0.00',
                    'total' => number_format($subtotal, 2, '.', ''),
                    'currency' => $shop->currency,
                    'customer_name' => $customer->name,
                    'customer_phone' => $customer->phone,
                    'sold_at' => $soldAt,
                ],
            );

            PosSaleItem::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'pos_sale_id' => $sale->getKey(),
                    'product_id' => $product->getKey(),
                ],
                [
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'quantity' => number_format($quantity, 3, '.', ''),
                    'unit_price' => $product->selling_price,
                    'cost_price' => $product->cost_price,
                    'discount' => '0.00',
                    'subtotal' => number_format($subtotal, 2, '.', ''),
                ],
            );
            PosPayment::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'pos_sale_id' => $sale->getKey(),
                    'kind' => 'payment',
                    'method' => 'cash',
                ],
                [
                    'amount' => number_format($subtotal, 2, '.', ''),
                    'amount_received' => number_format($subtotal + 1000, 2, '.', ''),
                    'change_amount' => '1000.00',
                    'recorded_by' => $cashier->getKey(),
                    'recorded_at' => $soldAt,
                ],
            );

            if ($sale->wasRecentlyCreated) {
                $session->increment('cash_sales', number_format($subtotal, 2, '.', ''));
                $session->increment('receipt_sequence');
            }

            $this->seedProductMovement(
                $shop,
                $product,
                $cashier,
                InventoryTransactionType::Sale,
                'pos_sale',
                (int) $sale->getKey(),
                -$quantity,
                0,
                'Stock sold through a local scale demo POS sale.',
            );
        }
    }

    private function seedExpenses(Shop $shop, User $owner): void
    {
        $categories = [
            'rent' => 'Rent',
            'salary' => 'Salary',
            'electricity' => 'Electricity',
            'internet' => 'Internet',
            'transport' => 'Transport',
            'marketing' => 'Marketing',
            'supplies' => 'Supplies',
            'maintenance' => 'Maintenance',
        ];
        foreach ($categories as $slug => $name) {
            ExpenseCategory::query()->firstOrCreate(
                ['shop_id' => $shop->getKey(), 'slug' => $slug],
                ['name' => $name],
            );
        }

        $expenseCategories = ExpenseCategory::query()->where('shop_id', $shop->getKey())->get()->keyBy('slug');
        foreach (range(1, self::EXPENSE_COUNT) as $number) {
            $category = array_values($categories)[$number % count($categories)];
            $slug = array_keys($categories)[$number % count($categories)];
            Expense::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'title' => sprintf('Local scale operating expense %04d', $number),
                ],
                [
                    'category_id' => $expenseCategories[$slug]->getKey(),
                    'amount' => number_format(5000 + (($number * 1279) % 150000), 2, '.', ''),
                    'expense_date' => now()->subDays($number % 90)->toDateString(),
                    'payment_method' => ['cash', 'bank_transfer', 'kbzpay'][$number % 3],
                    'description' => sprintf('Sample %s expense for local financial reports.', strtolower($category)),
                    'created_by' => $owner->getKey(),
                ],
            );
        }
    }

    /**
     * @param  Collection<int, ShopCustomer>  $customers
     * @param  Collection<int, Product>  $products
     */
    private function seedStorefrontExtras(Shop $shop, Collection $customers, Collection $products): void
    {
        for ($number = 1; $number <= self::BUNDLE_COUNT; $number++) {
            $firstProduct = $products[($number * 2 - 1) % $products->count()];
            $secondProduct = $products[($number * 2) % $products->count()];
            $price = (int) $firstProduct->selling_price + (int) $secondProduct->selling_price - 1000;
            $bundle = ProductBundle::query()->firstOrCreate(
                ['shop_id' => $shop->getKey(), 'slug' => sprintf('scale-bundle-%03d', $number)],
                [
                    'name' => sprintf('Sample Bundle %03d', $number),
                    'description' => 'A sample multi-product bundle for storefront testing.',
                    'sku' => sprintf('SCALE-BUNDLE-%03d', $number),
                    'status' => 'active',
                    'pricing_mode' => 'fixed',
                    'selling_price' => number_format($price, 2, '.', ''),
                    'discount_value' => '1000.00',
                    'starts_at' => now()->subDay(),
                    'ends_at' => now()->addMonths(3),
                    'featured' => $number % 5 === 0,
                ],
            );

            foreach ([$firstProduct, $secondProduct] as $product) {
                ProductBundleItem::query()->firstOrCreate(
                    [
                        'shop_id' => $shop->getKey(),
                        'bundle_id' => $bundle->getKey(),
                        'product_id' => $product->getKey(),
                        'product_variant_id' => null,
                    ],
                    ['quantity' => '1.000'],
                );
            }
        }

        for ($number = 1; $number <= self::STOREFRONT_EXTRA_COUNT; $number++) {
            $customer = $customers[($number - 1) % $customers->count()];
            $product = $products[($number * 13 - 1) % $products->count()];

            ProductReview::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'shop_customer_id' => $customer->getKey(),
                    'product_id' => $product->getKey(),
                ],
                [
                    'rating' => 3 + ($number % 3),
                    'content' => 'Sample verified-customer feedback for local storefront testing.',
                    'status' => $number % 4 === 0 ? 'pending' : 'approved',
                ],
            );

            DB::table('wishlist_items')->insertOrIgnore([
                'shop_id' => $shop->getKey(),
                'shop_customer_id' => $customer->getKey(),
                'product_id' => $products[($number * 17 - 1) % $products->count()]->getKey(),
                'created_at' => now()->subDays($number % 30),
                'updated_at' => now()->subDays($number % 30),
            ]);

            $cart = Cart::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'customer_id' => $customer->customer_id,
                ],
                [
                    'shop_customer_id' => $customer->getKey(),
                    'currency' => $shop->currency,
                ],
            );
            $cartProduct = $products[($number * 19 - 1) % $products->count()];
            CartItem::query()->firstOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'cart_id' => $cart->getKey(),
                    'product_id' => $cartProduct->getKey(),
                    'product_variant_id' => null,
                ],
                [
                    'quantity' => '1.000',
                    'unit_price' => $cartProduct->selling_price,
                ],
            );
        }
    }

    private function orderStatus(int $number): OrderStatus
    {
        return match ($number % 6) {
            0 => OrderStatus::Delivered,
            1 => OrderStatus::Completed,
            2 => OrderStatus::Processing,
            3 => OrderStatus::Pending,
            4 => OrderStatus::Cancelled,
            default => OrderStatus::Shipping,
        };
    }

    private function seedProductMovement(
        Shop $shop,
        Product $product,
        User $actor,
        InventoryTransactionType $type,
        string $referenceType,
        int $referenceId,
        int $quantityChange,
        int $reservedQuantityChange,
        string $reason,
    ): void {
        $inventory = Inventory::query()
            ->where('shop_id', $shop->getKey())
            ->where('product_id', $product->getKey())
            ->whereNull('product_variant_id')
            ->firstOrFail();
        $this->recordInventoryMovement(
            $shop,
            $product,
            $inventory,
            $actor,
            $type,
            $referenceType,
            $referenceId,
            number_format($quantityChange, 3, '.', ''),
            number_format($reservedQuantityChange, 3, '.', ''),
            $reason,
        );
    }

    private function recordInventoryMovement(
        Shop $shop,
        Product $product,
        Inventory $inventory,
        User $actor,
        InventoryTransactionType $type,
        string $referenceType,
        int $referenceId,
        string $quantityChange,
        string $reservedQuantityChange,
        string $reason,
    ): void {
        $existing = InventoryTransaction::query()
            ->where('shop_id', $shop->getKey())
            ->where('inventory_id', $inventory->getKey())
            ->where('type', $type->value)
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->first();
        if ($existing) {
            return;
        }

        $quantityBefore = (int) round((float) $inventory->quantity * 1000);
        $reservedBefore = (int) round((float) $inventory->reserved_quantity * 1000);
        $quantityChangeUnits = (int) round((float) $quantityChange * 1000);
        $reservedChangeUnits = (int) round((float) $reservedQuantityChange * 1000);
        $quantityAfter = $quantityBefore + $quantityChangeUnits;
        $reservedAfter = $reservedBefore + $reservedChangeUnits;

        InventoryTransaction::query()->create([
            'shop_id' => $shop->getKey(),
            'inventory_id' => $inventory->getKey(),
            'product_id' => $product->getKey(),
            'type' => $type,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'quantity_before' => number_format($quantityBefore / 1000, 3, '.', ''),
            'quantity_change' => $quantityChange,
            'quantity_after' => number_format($quantityAfter / 1000, 3, '.', ''),
            'reserved_quantity_before' => number_format($reservedBefore / 1000, 3, '.', ''),
            'reserved_quantity_change' => $reservedQuantityChange,
            'reserved_quantity_after' => number_format($reservedAfter / 1000, 3, '.', ''),
            'reason' => $reason,
            'user_id' => $actor->getKey(),
        ]);
        $inventory->forceFill([
            'quantity' => number_format($quantityAfter / 1000, 3, '.', ''),
            'reserved_quantity' => number_format($reservedAfter / 1000, 3, '.', ''),
        ])->save();
    }

    private function refreshCustomerOrderSummaries(Shop $shop): void
    {
        $summaries = Order::query()
            ->where('shop_id', $shop->getKey())
            ->where('order_number', 'like', 'SCALE-ORDER-%')
            ->selectRaw('shop_customer_id, COUNT(*) as order_count, SUM(total) as spending, MAX(placed_at) as last_order')
            ->groupBy('shop_customer_id')
            ->get();

        foreach ($summaries as $summary) {
            ShopCustomer::query()->where('shop_id', $shop->getKey())
                ->whereKey($summary->shop_customer_id)
                ->update([
                    'total_orders' => $summary->order_count,
                    'total_spending' => $summary->spending,
                    'last_order_at' => $summary->last_order,
                ]);
        }
    }
}
