<?php

namespace Tests\Feature;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSession;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\StoredFile;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseFinanceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.platform_domain' => 'myanmarbiz.com']);
        $this->seed();
    }

    public function test_shop_owner_can_manage_tenant_expenses_and_get_monthly_summary(): void
    {
        [$shop, $host, $owner, $token] = $this->makeShopOwner('finance-expense');
        $categories = $this->withToken($token)->getJson("http://{$host}/api/v1/shop/expenses/categories")
            ->assertOk()
            ->assertJsonPath('data.categories.0.slug', 'electricity');
        $rent = collect($categories->json('data.categories'))->firstWhere('slug', 'rent');
        $file = $this->privateExpenseFile($shop, $owner);

        $expense = $this->withToken($token)->postJson("http://{$host}/api/v1/shop/expenses", [
            'category_id' => $rent['id'],
            'title' => 'November rent',
            'amount' => '150000.25',
            'expense_date' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
            'description' => 'Shop premises rent',
            'attachment_file_id' => $file->id,
        ])->assertCreated()
            ->assertJsonPath('data.expense.amount', '150000.25')
            ->assertJsonPath('data.expense.category.slug', 'rent')
            ->assertJsonPath('data.expense.attachment.visibility', 'private')
            ->assertJsonPath('data.expense.created_by', $owner->id);

        $expenseId = $expense->json('data.expense.id');
        $this->assertDatabaseHas('expenses', [
            'id' => $expenseId,
            'shop_id' => $shop->id,
            'created_by' => $owner->id,
            'attachment_file_id' => $file->id,
            'amount' => '150000.25',
        ]);

        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/expenses/{$expenseId}")
            ->assertOk()
            ->assertJsonPath('data.expense.title', 'November rent');
        $this->withToken($token)->putJson("http://{$host}/api/v1/shop/expenses/{$expenseId}", [
            'amount' => '155000.00',
            'description' => 'Updated premises rent',
        ])->assertOk()
            ->assertJsonPath('data.expense.amount', '155000.00');
        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/expenses/summary?month=".now()->format('Y-m'))
            ->assertOk()
            ->assertJsonPath('data.total', '155000.00')
            ->assertJsonPath('data.expense_count', 1)
            ->assertJsonPath('data.categories.0.name', 'Rent');

        $this->withToken($token)->deleteJson("http://{$host}/api/v1/shop/expenses/{$expenseId}")
            ->assertOk();
        $this->assertSoftDeleted('expenses', ['id' => $expenseId]);
        $this->assertDatabaseHas('audit_logs', [
            'shop_id' => $shop->id,
            'user_id' => $owner->id,
            'module' => 'expenses',
            'action' => 'expense.created',
            'entity_id' => $expenseId,
        ]);
        $this->assertSame(3, AuditLog::query()->where('entity_type', Expense::class)->where('entity_id', $expenseId)->count());

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->getJson("/api/v1/files/{$file->id}")->assertUnauthorized();
    }

    public function test_expense_and_private_attachment_cannot_be_accessed_across_shops(): void
    {
        [$shopA, $hostA, , $tokenA] = $this->makeShopOwner('finance-a');
        [$shopB, , $ownerB] = $this->makeShopOwner('finance-b');
        $this->assertTrue($ownerB->hasPermission('expenses.manage', $shopB));
        $this->app->forgetScopedInstances();
        $categoryA = $this->expenseCategory($hostA, $tokenA, 'other');
        $categoryB = ExpenseCategory::query()->create([
            'shop_id' => $shopB->id,
            'name' => 'Other',
            'slug' => 'other',
        ]);
        $fileB = $this->privateExpenseFile($shopB, $ownerB);
        $expenseB = Expense::query()->create([
            'shop_id' => $shopB->id,
            'category_id' => $categoryB->id,
            'title' => 'Tenant B expense',
            'amount' => '10.00',
            'expense_date' => now()->toDateString(),
            'payment_method' => 'cash',
            'created_by' => $ownerB->id,
        ]);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)->postJson("http://{$hostA}/api/v1/shop/expenses", [
            'category_id' => $categoryB->id,
            'title' => 'Cross-shop category',
            'amount' => '10.00',
            'expense_date' => now()->toDateString(),
            'payment_method' => 'cash',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['category_id']);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)->postJson("http://{$hostA}/api/v1/shop/expenses", [
            'category_id' => $categoryA,
            'title' => 'Cross-shop file',
            'amount' => '10.00',
            'expense_date' => now()->toDateString(),
            'payment_method' => 'cash',
            'attachment_file_id' => $fileB->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['attachment_file_id']);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)->getJson("http://{$hostA}/api/v1/shop/expenses/{$expenseB->id}")
            ->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)->getJson("/api/v1/files/{$fileB->id}")->assertForbidden();
    }

    public function test_non_finance_member_cannot_view_or_change_expenses(): void
    {
        [$shop, $host] = $this->makeShopOwner('finance-permission');
        $cashier = User::factory()->create();
        $shop->members()->create([
            'user_id' => $cashier->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        UserRole::query()->create([
            'user_id' => $cashier->id,
            'role_id' => Role::query()->where('slug', 'cashier')->value('id'),
            'shop_id' => $shop->id,
        ]);

        $this->withToken($cashier->createToken('cashier', ['api'])->plainTextToken)
            ->getJson("http://{$host}/api/v1/shop/expenses")
            ->assertForbidden();
    }

    public function test_profit_report_subtracts_cogs_and_expenses_and_flags_missing_cost_snapshots(): void
    {
        [$shop, $host, $owner, $token] = $this->makeShopOwner('finance-profit');
        $categoryId = $this->expenseCategory($host, $token, 'rent');
        $product = Product::factory()->active()->create([
            'shop_id' => $shop->id,
            'cost_price' => '12.50',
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
            'receipt_number' => 'FIN-000001',
            'status' => 'completed',
            'idempotency_hash' => hash('sha256', 'finance-report-sale'),
            'request_hash' => hash('sha256', 'finance-report-payload'),
            'subtotal' => '100.00',
            'discount_total' => '20.00',
            'total' => '80.00',
            'currency' => $shop->currency,
            'sold_at' => now(),
        ]);
        PosSaleItem::query()->create([
            'shop_id' => $shop->id,
            'pos_sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => '2.000',
            'unit_price' => '50.00',
            'cost_price' => '12.50',
            'discount' => '20.00',
            'subtotal' => '100.00',
        ]);
        $this->withToken($token)->postJson("http://{$host}/api/v1/shop/expenses", [
            'category_id' => $categoryId,
            'title' => 'Monthly rent',
            'amount' => '15.00',
            'expense_date' => now()->toDateString(),
            'payment_method' => 'cash',
        ])->assertCreated();

        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/reports/profit?month=".now()->format('Y-m'))
            ->assertOk()
            ->assertJsonPath('data.revenue', '80.00')
            ->assertJsonPath('data.cost_of_goods_sold', '25.00')
            ->assertJsonPath('data.operating_expenses', '15.00')
            ->assertJsonPath('data.gross_profit', '55.00')
            ->assertJsonPath('data.net_profit', '40.00')
            ->assertJsonPath('data.profit_complete', true);

        $incompleteSale = PosSale::query()->create([
            'shop_id' => $shop->id,
            'pos_session_id' => $session->id,
            'cashier_id' => $owner->id,
            'receipt_number' => 'FIN-000002',
            'status' => 'completed',
            'idempotency_hash' => hash('sha256', 'finance-report-sale-2'),
            'request_hash' => hash('sha256', 'finance-report-payload-2'),
            'subtotal' => '20.00',
            'discount_total' => '0.00',
            'total' => '20.00',
            'currency' => $shop->currency,
            'sold_at' => now(),
        ]);
        PosSaleItem::query()->create([
            'shop_id' => $shop->id,
            'pos_sale_id' => $incompleteSale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => '1.000',
            'unit_price' => '20.00',
            'cost_price' => null,
            'discount' => '0.00',
            'subtotal' => '20.00',
        ]);

        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("http://{$host}/api/v1/shop/reports/profit?month=".now()->format('Y-m'))
            ->assertOk()
            ->assertJsonPath('data.revenue', '100.00')
            ->assertJsonPath('data.cost_of_goods_sold', null)
            ->assertJsonPath('data.known_cost_of_goods_sold', '25.00')
            ->assertJsonPath('data.gross_profit', null)
            ->assertJsonPath('data.net_profit', null)
            ->assertJsonPath('data.profit_complete', false)
            ->assertJsonPath('data.missing_cost_snapshot_lines', 1);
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

        return [$shop, $host, $owner, $owner->createToken('expense-owner', ['api'])->plainTextToken];
    }

    private function expenseCategory(string $host, string $token, string $slug): int
    {
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $response = $this->withToken($token)->getJson("http://{$host}/api/v1/shop/expenses/categories")->assertOk();

        return (int) collect($response->json('data.categories'))->firstWhere('slug', $slug)['id'];
    }

    private function privateExpenseFile(Shop $shop, User $uploader): StoredFile
    {
        return StoredFile::query()->create([
            'uuid' => (string) str()->uuid(),
            'shop_id' => $shop->id,
            'uploaded_by' => $uploader->id,
            'disk' => 'local',
            'path' => 'expenses/private-proof.pdf',
            'original_name' => 'private-proof.pdf',
            'filename' => 'private-proof.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size' => 100,
            'visibility' => FileVisibility::Private,
            'category' => FileCategory::ExpenseDocument,
        ]);
    }
}
