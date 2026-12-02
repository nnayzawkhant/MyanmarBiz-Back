<?php

namespace Tests\Feature;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Jobs\GenerateReportExportJob;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PosPayment;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSession;
use App\Models\Product;
use App\Models\ReportExport;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\ShopDomain;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Reporting\ReportExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReportingApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        Storage::fake('local');
        config(['file-management.private_disk' => 'local']);
        $this->seed();
    }

    public function test_reports_return_tenant_filtered_sales_products_customers_payments_and_inventory(): void
    {
        [$shop, $host, $owner, $token] = $this->makeShopOwner('reports-main');
        [$product, $category, $customer, $shopCustomer, $order, $sale] = $this->makeSalesData($shop, $owner);
        $otherShop = Shop::factory()->active()->create();
        $otherProduct = Product::factory()->active()->create(['shop_id' => $otherShop->id]);
        $this->makeInventory($shop, $product, 10, 2);
        $this->makeInventory($otherShop, $otherProduct, 500, 0);

        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/reports/sales?period=today")
            ->assertOk()
            ->assertJsonPath('data.online.transactions', 1)
            ->assertJsonPath('data.online.subtotal', '100.00')
            ->assertJsonPath('data.pos.transactions', 1)
            ->assertJsonPath('data.combined.total', '140.00');

        $this->getReport($host, $token, 'pos-sales')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reference', 'RPT-POS-1');
        $this->getReport($host, $token, 'online-sales')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reference', $order->order_number);
        $this->getReport($host, $token, 'products')
            ->assertOk()
            ->assertJsonPath('data.0.product_id', $product->id)
            ->assertJsonPath('data.0.quantity_sold', 3);
        $this->getReport($host, $token, 'categories')
            ->assertOk()
            ->assertJsonPath('data.0.category_id', $category->id)
            ->assertJsonPath('data.0.quantity_sold', 3);
        $this->getReport($host, $token, 'customers')
            ->assertOk()
            ->assertJsonPath('data.0.id', $shopCustomer->id)
            ->assertJsonPath('data.0.orders', 2)
            ->assertJsonPath('data.0.spending', '140.00');
        $this->getReport($host, $token, 'payments')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
        $this->getReport($host, $token, 'inventory')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.available_quantity', 8)
            ->assertJsonPath('data.0.stock_status', 'in_stock');
        $this->getJson("http://{$host}/api/v1/shop/reports/inventory?period=this_month&stock_status=low_stock")
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $expenseCategory = ExpenseCategory::query()->create([
            'shop_id' => $shop->id,
            'name' => 'Rent',
            'slug' => 'rent',
        ]);
        Expense::query()->create([
            'shop_id' => $shop->id,
            'category_id' => $expenseCategory->id,
            'title' => 'Monthly rent',
            'amount' => '10.00',
            'expense_date' => now()->toDateString(),
            'payment_method' => 'cash',
            'created_by' => $owner->id,
        ]);
        $this->getReport($host, $token, 'expenses')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.amount', '10.00');
        $this->getJson("http://{$host}/api/v1/shop/reports/profit-loss?period=this_month")
            ->assertOk()
            ->assertJsonPath('data.revenue', '140.00')
            ->assertJsonPath('data.cost_of_goods_sold', '30.00')
            ->assertJsonPath('data.operating_expenses', '10.00')
            ->assertJsonPath('data.net_profit', '100.00');
        $this->getReport($host, $token, 'daily-sales')
            ->assertOk()
            ->assertJsonPath('data.0.revenue', '140.00');
        $this->getReport($host, $token, 'monthly-sales')
            ->assertOk()
            ->assertJsonPath('data.0.revenue', '140.00');
        $this->getReport($host, $token, 'cashier-performance')
            ->assertOk()
            ->assertJsonPath('data.0.cashier_id', $owner->id)
            ->assertJsonPath('data.0.net_sales', '40.00');

        $this->assertSame($shop->id, $shopCustomer->shop_id);
        $this->assertSame($customer->id, $shopCustomer->customer_id);
    }

    public function test_reports_apply_periods_and_validate_custom_date_ranges(): void
    {
        [$shop, $host, $owner, $token] = $this->makeShopOwner('reports-periods');
        [$product, , , , $todayOrder] = $this->makeSalesData($shop, $owner);
        $yesterdayOrder = Order::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $todayOrder->customer_id,
            'shop_customer_id' => $todayOrder->shop_customer_id,
            'order_number' => 'ORDER-YESTERDAY',
            'status' => 'completed',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'currency' => $shop->currency,
            'subtotal' => '5.00',
            'discount_total' => '0.00',
            'shipping_fee' => '0.00',
            'tax_total' => '0.00',
            'total' => '5.00',
            'shipping_address' => ['line' => 'old'],
            'customer_name' => 'Report customer',
            'placed_at' => now()->subDay(),
        ]);
        OrderItem::query()->create([
            'shop_id' => $shop->id,
            'order_id' => $yesterdayOrder->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => '1.000',
            'unit_price' => '5.00',
            'cost_price' => '1.00',
            'discount' => '0.00',
            'subtotal' => '5.00',
        ]);

        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/reports/online-sales?period=today")
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
        $this->getJson("http://{$host}/api/v1/shop/reports/online-sales?period=yesterday")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reference', 'ORDER-YESTERDAY');
        $this->getJson("http://{$host}/api/v1/shop/reports/online-sales?period=custom&from_date=".now()->toDateString().'&to_date='.now()->subDay()->toDateString())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to_date']);
        $this->getJson("http://{$host}/api/v1/shop/reports/sales?period=custom&from_date=".now()->toDateString().'&to_date='.now()->toDateString())
            ->assertOk();
    }

    public function test_reports_and_exports_are_authorized_and_exports_run_in_queue(): void
    {
        [$shop, $host, $owner, $token] = $this->makeShopOwner('reports-export');
        Queue::fake();

        $response = $this->withToken($token)->postJson("http://{$host}/api/v1/shop/reports/exports", [
            'report' => 'products',
            'format' => 'xlsx',
            'period' => 'this_month',
        ])->assertAccepted()
            ->assertJsonPath('data.export.status', 'queued')
            ->assertJsonPath('data.export.format', 'xlsx');
        $exportId = $response->json('data.export.id');

        Queue::assertPushed(GenerateReportExportJob::class);
        $this->postJson("http://{$host}/api/v1/shop/reports/exports", [
            'report' => 'profit-loss',
            'format' => 'csv',
            'period' => 'this_month',
        ])->assertAccepted()
            ->assertJsonPath('data.export.report', 'profit-loss');
        $this->getJson("http://{$host}/api/v1/shop/reports/exports/{$exportId}")
            ->assertOk()
            ->assertJsonPath('data.export.status', 'queued');
        [$otherShop] = $this->makeShopOwner('reports-other');
        $otherExport = ReportExport::query()->create([
            'shop_id' => $otherShop->id,
            'requested_by' => User::query()->where('id', $otherShop->owner_id)->value('id'),
            'report' => 'products',
            'format' => 'csv',
            'status' => 'queued',
            'filters' => ['period' => 'this_month'],
        ]);
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/reports/exports/{$otherExport->id}")
            ->assertNotFound();

        $staff = User::factory()->create();
        $shop->members()->create([
            'user_id' => $staff->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::query()->create([
            'user_id' => $staff->id,
            'role_id' => Role::query()->where('slug', 'cashier')->value('id'),
            'shop_id' => $shop->id,
        ]);
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($staff->createToken('reports-no-access')->plainTextToken)
            ->getJson("http://{$host}/api/v1/shop/reports/sales")
            ->assertForbidden();

        $this->assertTrue($owner->hasPermission('reports.view', $shop));
    }

    public function test_csv_xlsx_and_pdf_report_exports_produce_private_downloadable_files(): void
    {
        [$shop, , $owner] = $this->makeShopOwner('reports-formats');
        [$product] = $this->makeSalesData($shop, $owner);
        $this->makeInventory($shop, $product, 1, 0);

        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $export = ReportExport::query()->create([
                'shop_id' => $shop->id,
                'requested_by' => $owner->id,
                'report' => 'inventory',
                'format' => $format,
                'status' => 'queued',
                'filters' => [
                    'period' => 'this_month',
                    'from_date' => now()->startOfMonth()->toDateString(),
                    'to_date' => now()->endOfMonth()->toDateString(),
                ],
            ]);
            app(ReportExportService::class)->generate($export);
            $export->refresh()->load('file');
            $this->assertSame('ready', $export->status);
            $this->assertSame(FileCategory::Report, $export->file->category);
            $this->assertSame(FileVisibility::Private, $export->file->visibility);
            $contents = Storage::disk('local')->get($export->file->path);
            $this->assertNotSame('', $contents);
            if ($format === 'xlsx') {
                $this->assertStringStartsWith('PK', $contents);
            }
            if ($format === 'pdf') {
                $this->assertStringStartsWith('%PDF-', $contents);
            }
        }
    }

    private function getReport(string $host, string $token, string $report)
    {
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson("http://{$host}/api/v1/shop/reports/{$report}?period=this_month");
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
        $businessPlan = SubscriptionPlan::query()->where('slug', 'business')->firstOrFail();
        $shop->subscriptions()->create([
            'subscription_plan_id' => $businessPlan->id,
            'status' => 'active',
            'starts_at' => now(),
        ]);
        $host = $prefix.'-'.$shop->id.'.myanmarbiz.com';
        ShopDomain::factory()->active()->create([
            'shop_id' => $shop->id,
            'domain' => $host,
            'type' => 'subdomain',
        ]);

        return [$shop, $host, $owner, $owner->createToken('report-owner', ['api'])->plainTextToken];
    }

    /** @return array{Product, Category, Customer, ShopCustomer, Order, PosSale} */
    private function makeSalesData(Shop $shop, User $owner): array
    {
        $category = Category::query()->create([
            'shop_id' => $shop->id,
            'name' => 'Report category',
            'slug' => 'report-category',
            'status' => 'active',
        ]);
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'category_id' => $category->id,
            'cost_price' => '10.00',
            'selling_price' => '50.00',
        ]);
        $customer = Customer::query()->create();
        $shopCustomer = ShopCustomer::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $customer->id,
            'customer_code' => 'RPT-CUS-'.$shop->id,
            'name' => 'Report customer',
            'phone' => '09123456789',
            'status' => 'active',
            'total_orders' => 1,
            'total_spending' => '100.00',
        ]);
        $order = Order::query()->create([
            'shop_id' => $shop->id,
            'customer_id' => $customer->id,
            'shop_customer_id' => $shopCustomer->id,
            'order_number' => 'ORDER-RPT-'.$shop->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'currency' => $shop->currency,
            'subtotal' => '100.00',
            'discount_total' => '0.00',
            'shipping_fee' => '0.00',
            'tax_total' => '0.00',
            'total' => '100.00',
            'shipping_address' => ['line' => 'test'],
            'customer_name' => $shopCustomer->name,
            'placed_at' => now(),
        ]);
        OrderItem::query()->create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => '2.000',
            'unit_price' => '50.00',
            'cost_price' => '10.00',
            'discount' => '0.00',
            'subtotal' => '100.00',
        ]);
        Payment::query()->create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'method' => 'cash_on_delivery',
            'status' => 'paid',
            'currency' => $shop->currency,
            'amount' => '100.00',
        ]);
        $session = PosSession::query()->create([
            'shop_id' => $shop->id,
            'user_id' => $owner->id,
            'status' => 'closed',
            'opening_cash' => '0.00',
            'opened_at' => now(),
            'closed_at' => now(),
        ]);
        $sale = PosSale::query()->create([
            'shop_id' => $shop->id,
            'pos_session_id' => $session->id,
            'cashier_id' => $owner->id,
            'customer_id' => $customer->id,
            'shop_customer_id' => $shopCustomer->id,
            'receipt_number' => 'RPT-POS-1',
            'status' => 'completed',
            'idempotency_hash' => hash('sha256', 'rpt-'.$shop->id),
            'request_hash' => hash('sha256', 'rpt-payload-'.$shop->id),
            'subtotal' => '40.00',
            'discount_total' => '0.00',
            'total' => '40.00',
            'currency' => $shop->currency,
            'sold_at' => now(),
        ]);
        PosSaleItem::query()->create([
            'shop_id' => $shop->id,
            'pos_sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => '1.000',
            'unit_price' => '40.00',
            'cost_price' => '10.00',
            'discount' => '0.00',
            'subtotal' => '40.00',
        ]);
        PosPayment::query()->create([
            'shop_id' => $shop->id,
            'pos_sale_id' => $sale->id,
            'kind' => 'payment',
            'method' => 'cash',
            'amount' => '40.00',
            'recorded_by' => $owner->id,
            'recorded_at' => now(),
        ]);

        return [$product, $category, $customer, $shopCustomer, $order, $sale];
    }

    private function makeInventory(Shop $shop, Product $product, int $quantity, int $reserved): void
    {
        Inventory::query()->create([
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
            'reserved_quantity' => $reserved,
            'reorder_level' => 1,
        ]);
    }
}
