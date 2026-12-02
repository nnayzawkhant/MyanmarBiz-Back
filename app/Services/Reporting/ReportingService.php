<?php

namespace App\Services\Reporting;

use App\Models\Expense;
use App\Models\Shop;
use App\Support\CartMoney;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ReportingService
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public function report(Shop $shop, string $report, array $filters): array|LengthAwarePaginator
    {
        $range = ReportDateRange::fromFilters($filters);

        return match ($report) {
            'sales' => $this->salesSummary($shop, $range, $filters),
            'pos_sales' => $this->paginate($this->posSalesQuery($shop, $range, $filters), $filters),
            'online_sales' => $this->paginate($this->onlineSalesQuery($shop, $range, $filters), $filters),
            'expenses' => $this->paginate($this->expensesQuery($shop, $range, $filters), $filters),
            'profit_loss' => $this->profitLoss($shop, $range),
            'products' => $this->paginate($this->bestProductsQuery($shop, $range, $filters), $filters),
            'categories' => $this->paginate($this->bestCategoriesQuery($shop, $range, $filters), $filters),
            'inventory' => $this->paginate($this->inventoryQuery($shop, $filters), $filters),
            'customers' => $this->paginate($this->customersQuery($shop, $range, $filters), $filters),
            'payments' => $this->paginate($this->paymentsQuery($shop, $range, $filters), $filters),
            'daily_sales' => $this->paginate($this->periodSalesQuery($shop, $range, $filters, 'day'), $filters),
            'monthly_sales' => $this->paginate($this->periodSalesQuery($shop, $range, $filters, 'month'), $filters),
            'cashier_performance' => $this->paginate($this->cashierPerformanceQuery($shop, $range, $filters), $filters),
            default => throw new \InvalidArgumentException('Unsupported report type.'),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function exportQuery(Shop $shop, string $report, array $filters): Builder
    {
        $range = ReportDateRange::fromFilters($filters);

        return match ($report) {
            'pos_sales' => $this->posSalesQuery($shop, $range, $filters),
            'online_sales' => $this->onlineSalesQuery($shop, $range, $filters),
            'expenses' => $this->expensesQuery($shop, $range, $filters),
            'products' => $this->bestProductsQuery($shop, $range, $filters),
            'categories' => $this->bestCategoriesQuery($shop, $range, $filters),
            'inventory' => $this->inventoryQuery($shop, $filters),
            'customers' => $this->customersQuery($shop, $range, $filters),
            'payments' => $this->paymentsQuery($shop, $range, $filters),
            'daily_sales' => $this->periodSalesQuery($shop, $range, $filters, 'day'),
            'monthly_sales' => $this->periodSalesQuery($shop, $range, $filters, 'month'),
            'cashier_performance' => $this->cashierPerformanceQuery($shop, $range, $filters),
            default => DB::query()->fromSub($this->salesRowsQuery($shop, $range, $filters), 'sales')
                ->orderByDesc('sold_at'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function salesSummary(Shop $shop, ReportDateRange $range, array $filters): array
    {
        $online = DB::table('orders')
            ->where('shop_id', $shop->getKey())
            ->whereIn('status', ['delivered', 'completed'])
            ->whereBetween('placed_at', [$range->from, $range->to]);
        $pos = DB::table('pos_sales')
            ->where('shop_id', $shop->getKey())
            ->where('status', 'completed')
            ->whereBetween('sold_at', [$range->from, $range->to]);
        if (isset($filters['status'])) {
            $online->where('status', $filters['status']);
            $pos->where('status', $filters['status']);
        } else {
            $online->whereIn('status', ['delivered', 'completed']);
            $pos->where('status', 'completed');
        }
        if (isset($filters['payment_method'])) {
            $online->where('payment_method', $filters['payment_method']);
            $pos->whereIn('id', DB::table('pos_payments')
                ->select('pos_sale_id')
                ->where('shop_id', $shop->getKey())
                ->where('kind', 'payment')
                ->where('method', $filters['payment_method']));
        }

        return [
            'period' => $range->toArray(),
            'online' => $this->aggregateSales($online, 'subtotal', 'discount_total', 'total'),
            'pos' => $this->aggregateSales($pos, 'subtotal', 'discount_total', 'total'),
            'combined' => $this->combineSales(
                $this->aggregateSales(clone $online, 'subtotal', 'discount_total', 'total'),
                $this->aggregateSales(clone $pos, 'subtotal', 'discount_total', 'total'),
            ),
        ];
    }

    /**
     * @return array{transactions: int, subtotal: string, discounts: string, total: string}
     */
    private function aggregateSales(Builder $query, string $subtotal, string $discount, string $total): array
    {
        $aggregate = $query->selectRaw(
            'COUNT(*) as transactions, COALESCE(SUM('.$subtotal.'), 0) as subtotal, COALESCE(SUM('.$discount.'), 0) as discounts, COALESCE(SUM('.$total.'), 0) as total',
        )->first();

        return [
            'transactions' => (int) $aggregate->transactions,
            'subtotal' => $this->money((string) $aggregate->subtotal),
            'discounts' => $this->money((string) $aggregate->discounts),
            'total' => $this->money((string) $aggregate->total),
        ];
    }

    /**
     * @param  array{transactions:int,subtotal:string,discounts:string,total:string}  $left
     * @param  array{transactions:int,subtotal:string,discounts:string,total:string}  $right
     * @return array{transactions:int,subtotal:string,discounts:string,total:string}
     */
    private function combineSales(array $left, array $right): array
    {
        return [
            'transactions' => $left['transactions'] + $right['transactions'],
            'subtotal' => CartMoney::sum([$left['subtotal'], $right['subtotal']]),
            'discounts' => CartMoney::sum([$left['discounts'], $right['discounts']]),
            'total' => CartMoney::sum([$left['total'], $right['total']]),
        ];
    }

    private function posSalesQuery(Shop $shop, ReportDateRange $range, array $filters): Builder
    {
        $query = DB::table('pos_sales')
            ->join('users as cashiers', 'cashiers.id', '=', 'pos_sales.cashier_id')
            ->where('pos_sales.shop_id', $shop->getKey())
            ->whereBetween('pos_sales.sold_at', [$range->from, $range->to])
            ->select([
                'pos_sales.id',
                'pos_sales.receipt_number as reference',
                'pos_sales.status',
                'pos_sales.subtotal',
                'pos_sales.discount_total as discounts',
                'pos_sales.total',
                'pos_sales.sold_at as occurred_at',
                'pos_sales.cashier_id',
                'cashiers.name as cashier_name',
            ]);
        if (isset($filters['status'])) {
            $query->where('pos_sales.status', $filters['status']);
        } else {
            $query->whereIn('pos_sales.status', ['completed', 'refunded']);
        }
        if (isset($filters['cashier_id'])) {
            $query->where('pos_sales.cashier_id', $filters['cashier_id']);
        }

        return $query->orderByDesc('pos_sales.sold_at');
    }

    private function onlineSalesQuery(Shop $shop, ReportDateRange $range, array $filters): Builder
    {
        $query = DB::table('orders')
            ->where('orders.shop_id', $shop->getKey())
            ->whereBetween('orders.placed_at', [$range->from, $range->to])
            ->select([
                'orders.id',
                'orders.order_number as reference',
                'orders.status',
                'orders.subtotal',
                'orders.discount_total as discounts',
                'orders.total',
                'orders.placed_at as occurred_at',
                'orders.customer_name',
                'orders.payment_status',
            ]);
        if (isset($filters['status'])) {
            $query->where('orders.status', $filters['status']);
        } else {
            $query->whereIn('orders.status', ['delivered', 'completed', 'pending', 'confirmed', 'processing', 'ready_to_ship', 'shipping']);
        }

        return $query->orderByDesc('orders.placed_at');
    }

    private function expensesQuery(Shop $shop, ReportDateRange $range, array $filters): Builder
    {
        $query = DB::table('expenses')
            ->join('expense_categories', function ($join): void {
                $join->on('expense_categories.id', '=', 'expenses.category_id')
                    ->on('expense_categories.shop_id', '=', 'expenses.shop_id');
            })
            ->where('expenses.shop_id', $shop->getKey())
            ->whereNull('expenses.deleted_at')
            ->whereBetween('expenses.expense_date', [$range->from->toDateString(), $range->to->toDateString()])
            ->select([
                'expenses.id',
                'expenses.title',
                'expenses.amount',
                'expenses.expense_date',
                'expenses.payment_method',
                'expense_categories.name as category',
            ]);
        if (isset($filters['category_id'])) {
            $query->where('expenses.category_id', $filters['category_id']);
        }

        return $query->orderByDesc('expenses.expense_date')->orderByDesc('expenses.id');
    }

    private function bestProductsQuery(Shop $shop, ReportDateRange $range, array $filters): Builder
    {
        $lines = $this->salesLines($shop, $range);
        $query = DB::query()->fromSub($lines, 'sales_lines')
            ->join('products', function ($join): void {
                $join->on('products.id', '=', 'sales_lines.product_id')
                    ->on('products.shop_id', '=', 'sales_lines.shop_id');
            })
            ->leftJoin('categories', function ($join): void {
                $join->on('categories.id', '=', 'products.category_id')
                    ->on('categories.shop_id', '=', 'products.shop_id');
            })
            ->where('products.shop_id', $shop->getKey())
            ->groupBy('products.id', 'products.name', 'products.sku', 'categories.name')
            ->selectRaw(
                'products.id as product_id, products.name as product_name, products.sku, categories.name as category_name, SUM(sales_lines.quantity) as quantity_sold, SUM(sales_lines.net_sales) as net_sales, COUNT(*) as line_count',
            );
        if (isset($filters['category_id'])) {
            $query->where('products.category_id', $filters['category_id']);
        }

        return $query->orderByDesc('quantity_sold')->orderBy('products.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function profitLoss(Shop $shop, ReportDateRange $range): array
    {
        $online = DB::table('order_items')
            ->join('orders', function ($join): void {
                $join->on('orders.id', '=', 'order_items.order_id')
                    ->on('orders.shop_id', '=', 'order_items.shop_id');
            })
            ->where('orders.shop_id', $shop->getKey())
            ->whereIn('orders.status', ['delivered', 'completed'])
            ->whereBetween('orders.placed_at', [$range->from, $range->to])
            ->selectRaw(
                'COALESCE(SUM(order_items.subtotal - order_items.discount), 0) as revenue, COALESCE(SUM(order_items.cost_price * order_items.quantity), 0) as cogs, COUNT(CASE WHEN order_items.cost_price IS NULL THEN 1 END) as missing_cost_lines',
            )
            ->first();
        $pos = DB::table('pos_sale_items')
            ->join('pos_sales', function ($join): void {
                $join->on('pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
                    ->on('pos_sales.shop_id', '=', 'pos_sale_items.shop_id');
            })
            ->where('pos_sales.shop_id', $shop->getKey())
            ->where('pos_sales.status', 'completed')
            ->whereBetween('pos_sales.sold_at', [$range->from, $range->to])
            ->selectRaw(
                'COALESCE(SUM(pos_sale_items.subtotal - pos_sale_items.discount), 0) as revenue, COALESCE(SUM(pos_sale_items.cost_price * pos_sale_items.quantity), 0) as cogs, COUNT(CASE WHEN pos_sale_items.cost_price IS NULL THEN 1 END) as missing_cost_lines',
            )
            ->first();
        $revenueCents = CartMoney::toCents((string) $online->revenue)
            + CartMoney::toCents((string) $pos->revenue);
        $cogsCents = CartMoney::toCents((string) $online->cogs)
            + CartMoney::toCents((string) $pos->cogs);
        $missingCostLines = (int) $online->missing_cost_lines + (int) $pos->missing_cost_lines;
        $expenseCents = CartMoney::toCents((string) Expense::query()
            ->where('shop_id', $shop->getKey())
            ->whereNull('deleted_at')
            ->whereBetween('expense_date', [$range->from->toDateString(), $range->to->toDateString()])
            ->sum('amount'));
        $complete = $missingCostLines === 0;

        return [
            'period' => $range->toArray(),
            'revenue' => CartMoney::fromCents($revenueCents),
            'cost_of_goods_sold' => $complete ? CartMoney::fromCents($cogsCents) : null,
            'known_cost_of_goods_sold' => CartMoney::fromCents($cogsCents),
            'operating_expenses' => CartMoney::fromCents($expenseCents),
            'gross_profit' => $complete ? CartMoney::fromCents($revenueCents - $cogsCents) : null,
            'net_profit' => $complete ? CartMoney::fromCents($revenueCents - $cogsCents - $expenseCents) : null,
            'profit_complete' => $complete,
            'missing_cost_snapshot_lines' => $missingCostLines,
        ];
    }

    private function bestCategoriesQuery(Shop $shop, ReportDateRange $range, array $filters): Builder
    {
        return DB::query()->fromSub($this->salesLines($shop, $range), 'sales_lines')
            ->join('products', function ($join): void {
                $join->on('products.id', '=', 'sales_lines.product_id')
                    ->on('products.shop_id', '=', 'sales_lines.shop_id');
            })
            ->join('categories', function ($join): void {
                $join->on('categories.id', '=', 'products.category_id')
                    ->on('categories.shop_id', '=', 'products.shop_id');
            })
            ->where('categories.shop_id', $shop->getKey())
            ->groupBy('categories.id', 'categories.name')
            ->selectRaw(
                'categories.id as category_id, categories.name as category_name, SUM(sales_lines.quantity) as quantity_sold, SUM(sales_lines.net_sales) as net_sales, COUNT(*) as line_count',
            )
            ->orderByDesc('quantity_sold')
            ->orderBy('categories.id');
    }

    private function inventoryQuery(Shop $shop, array $filters): Builder
    {
        return DB::table('inventories')
            ->join('products', function ($join): void {
                $join->on('products.id', '=', 'inventories.product_id')
                    ->on('products.shop_id', '=', 'inventories.shop_id');
            })
            ->leftJoin('product_variants', function ($join): void {
                $join->on('product_variants.id', '=', 'inventories.product_variant_id')
                    ->on('product_variants.shop_id', '=', 'inventories.shop_id');
            })
            ->where('inventories.shop_id', $shop->getKey())
            ->whereNull('products.deleted_at')
            ->whereNull('product_variants.deleted_at')
            ->selectRaw(
                "inventories.id, inventories.product_id, inventories.product_variant_id as variant_id, products.name as product_name, COALESCE(product_variants.sku, products.sku) as sku, inventories.quantity, inventories.reserved_quantity, inventories.quantity - inventories.reserved_quantity as available_quantity, inventories.reorder_level, CASE WHEN inventories.quantity - inventories.reserved_quantity <= 0 THEN 'out_of_stock' WHEN inventories.quantity - inventories.reserved_quantity <= inventories.reorder_level THEN 'low_stock' ELSE 'in_stock' END as stock_status",
            )
            ->when(isset($filters['stock_status']), function (Builder $query) use ($filters): void {
                match ($filters['stock_status']) {
                    'out_of_stock' => $query->whereRaw('(inventories.quantity - inventories.reserved_quantity) <= 0'),
                    'low_stock' => $query->whereRaw('(inventories.quantity - inventories.reserved_quantity) > 0')
                        ->whereRaw('(inventories.quantity - inventories.reserved_quantity) <= inventories.reorder_level'),
                    'in_stock' => $query->whereRaw('(inventories.quantity - inventories.reserved_quantity) > inventories.reorder_level'),
                };
            })
            ->when(isset($filters['search']), function (Builder $query) use ($filters): void {
                $search = '%'.$filters['search'].'%';
                $query->where(fn (Builder $builder) => $builder
                    ->where('products.name', 'like', $search)
                    ->orWhere('products.sku', 'like', $search)
                    ->orWhere('product_variants.sku', 'like', $search));
            })
            ->orderBy('products.name')
            ->orderBy('inventories.product_variant_id');
    }

    private function customersQuery(Shop $shop, ReportDateRange $range, array $filters): Builder
    {
        $sales = $this->customerSales($shop, $range);

        return DB::table('shop_customers')
            ->leftJoinSub($sales, 'customer_sales', function ($join): void {
                $join->on('customer_sales.shop_customer_id', '=', 'shop_customers.id')
                    ->on('customer_sales.shop_id', '=', 'shop_customers.shop_id');
            })
            ->where('shop_customers.shop_id', $shop->getKey())
            ->whereNull('shop_customers.deleted_at')
            ->selectRaw(
                'shop_customers.id, shop_customers.customer_code, shop_customers.name, shop_customers.phone, COALESCE(customer_sales.order_count, 0) as orders, COALESCE(customer_sales.spending, 0) as spending, customer_sales.last_order_at',
            )
            ->when(isset($filters['search']), function (Builder $query) use ($filters): void {
                $search = '%'.$filters['search'].'%';
                $query->where(fn (Builder $builder) => $builder
                    ->where('shop_customers.name', 'like', $search)
                    ->orWhere('shop_customers.phone', 'like', $search)
                    ->orWhere('shop_customers.customer_code', 'like', $search));
            })
            ->orderByDesc('spending')
            ->orderBy('shop_customers.id');
    }

    private function paymentsQuery(Shop $shop, ReportDateRange $range, array $filters): Builder
    {
        $online = DB::table('payments')
            ->where('shop_id', $shop->getKey())
            ->whereBetween('created_at', [$range->from, $range->to])
            ->selectRaw("'online' as channel, method, status, amount, created_at as occurred_at, order_id as reference_id");
        $pos = DB::table('pos_payments')
            ->join('pos_sales', function ($join): void {
                $join->on('pos_sales.id', '=', 'pos_payments.pos_sale_id')
                    ->on('pos_sales.shop_id', '=', 'pos_payments.shop_id');
            })
            ->where('pos_payments.shop_id', $shop->getKey())
            ->whereBetween('pos_payments.recorded_at', [$range->from, $range->to])
            ->selectRaw(
                "'pos' as channel, pos_payments.method, pos_payments.kind as status, pos_payments.amount, pos_payments.recorded_at as occurred_at, pos_payments.pos_sale_id as reference_id",
            );

        return DB::query()->fromSub($online->unionAll($pos), 'payments_report')
            ->orderByDesc('occurred_at');
    }

    private function periodSalesQuery(Shop $shop, ReportDateRange $range, array $filters, string $period): Builder
    {
        $dateFormat = $period === 'day' ? '%Y-%m-%d' : '%Y-%m';
        $orderDate = DB::table('order_items')
            ->join('orders', function ($join): void {
                $join->on('orders.id', '=', 'order_items.order_id')
                    ->on('orders.shop_id', '=', 'order_items.shop_id');
            })
            ->where('orders.shop_id', $shop->getKey())
            ->whereIn('orders.status', ['delivered', 'completed'])
            ->whereBetween('orders.placed_at', [$range->from, $range->to])
            ->selectRaw(
                DB::connection()->getDriverName() === 'sqlite'
                    ? "orders.shop_id, strftime('{$dateFormat}', orders.placed_at) as period, order_items.subtotal - order_items.discount as revenue, 'online' as channel"
                    : "orders.shop_id, DATE_FORMAT(orders.placed_at, '{$dateFormat}') as period, order_items.subtotal - order_items.discount as revenue, 'online' as channel",
            );
        $posDate = DB::table('pos_sale_items')
            ->join('pos_sales', function ($join): void {
                $join->on('pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
                    ->on('pos_sales.shop_id', '=', 'pos_sale_items.shop_id');
            })
            ->where('pos_sales.shop_id', $shop->getKey())
            ->where('pos_sales.status', 'completed')
            ->whereBetween('pos_sales.sold_at', [$range->from, $range->to])
            ->selectRaw(
                DB::connection()->getDriverName() === 'sqlite'
                    ? "pos_sales.shop_id, strftime('{$dateFormat}', pos_sales.sold_at) as period, pos_sale_items.subtotal - pos_sale_items.discount as revenue, 'pos' as channel"
                    : "pos_sales.shop_id, DATE_FORMAT(pos_sales.sold_at, '{$dateFormat}') as period, pos_sale_items.subtotal - pos_sale_items.discount as revenue, 'pos' as channel",
            );

        return DB::query()->fromSub($orderDate->unionAll($posDate), 'daily_sales')
            ->groupBy('period')
            ->selectRaw(
                'period, SUM(revenue) as revenue, SUM(CASE WHEN channel = \'online\' THEN revenue ELSE 0 END) as online_revenue, SUM(CASE WHEN channel = \'pos\' THEN revenue ELSE 0 END) as pos_revenue, COUNT(*) as item_lines',
            )
            ->orderBy('period');
    }

    private function cashierPerformanceQuery(Shop $shop, ReportDateRange $range, array $filters): Builder
    {
        $query = DB::table('pos_sales')
            ->join('users', 'users.id', '=', 'pos_sales.cashier_id')
            ->where('pos_sales.shop_id', $shop->getKey())
            ->whereIn('pos_sales.status', ['completed', 'refunded'])
            ->whereBetween('pos_sales.sold_at', [$range->from, $range->to])
            ->groupBy('users.id', 'users.name')
            ->selectRaw(
                'users.id as cashier_id, users.name as cashier_name, COUNT(*) as transactions, SUM(CASE WHEN pos_sales.status = \'completed\' THEN pos_sales.total ELSE 0 END) as net_sales, SUM(CASE WHEN pos_sales.status = \'refunded\' THEN 1 ELSE 0 END) as refunds',
            );
        if (isset($filters['cashier_id'])) {
            $query->where('pos_sales.cashier_id', $filters['cashier_id']);
        }

        return $query->orderByDesc('net_sales');
    }

    private function salesRowsQuery(Shop $shop, ReportDateRange $range, array $filters): Builder
    {
        $online = DB::table('orders')
            ->where('shop_id', $shop->getKey())
            ->whereBetween('placed_at', [$range->from, $range->to])
            ->selectRaw(
                "shop_id, id, order_number as reference, status, subtotal, discount_total as discounts, total, placed_at as sold_at, 'online' as channel",
            );
        $pos = DB::table('pos_sales')
            ->where('shop_id', $shop->getKey())
            ->whereBetween('sold_at', [$range->from, $range->to])
            ->selectRaw(
                "shop_id, id, receipt_number as reference, status, subtotal, discount_total as discounts, total, sold_at, 'pos' as channel",
            );

        return DB::query()->fromSub($online->unionAll($pos), 'sales')
            ->orderByDesc('sold_at');
    }

    private function salesLines(Shop $shop, ReportDateRange $range): Builder
    {
        $orders = DB::table('order_items')
            ->join('orders', function ($join): void {
                $join->on('orders.id', '=', 'order_items.order_id')
                    ->on('orders.shop_id', '=', 'order_items.shop_id');
            })
            ->where('orders.shop_id', $shop->getKey())
            ->whereIn('orders.status', ['delivered', 'completed'])
            ->whereBetween('orders.placed_at', [$range->from, $range->to])
            ->selectRaw(
                'order_items.shop_id, order_items.product_id, order_items.quantity, order_items.subtotal - order_items.discount as net_sales',
            );
        $pos = DB::table('pos_sale_items')
            ->join('pos_sales', function ($join): void {
                $join->on('pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
                    ->on('pos_sales.shop_id', '=', 'pos_sale_items.shop_id');
            })
            ->where('pos_sales.shop_id', $shop->getKey())
            ->where('pos_sales.status', 'completed')
            ->whereBetween('pos_sales.sold_at', [$range->from, $range->to])
            ->selectRaw(
                'pos_sale_items.shop_id, pos_sale_items.product_id, pos_sale_items.quantity, pos_sale_items.subtotal - pos_sale_items.discount as net_sales',
            );

        return $orders->unionAll($pos);
    }

    private function customerSales(Shop $shop, ReportDateRange $range): Builder
    {
        $orders = DB::table('orders')
            ->where('shop_id', $shop->getKey())
            ->whereIn('status', ['delivered', 'completed'])
            ->whereBetween('placed_at', [$range->from, $range->to])
            ->selectRaw('shop_id, shop_customer_id, total as spending, placed_at as occurred_at');
        $pos = DB::table('pos_sales')
            ->where('shop_id', $shop->getKey())
            ->whereNotNull('shop_customer_id')
            ->where('status', 'completed')
            ->whereBetween('sold_at', [$range->from, $range->to])
            ->selectRaw('shop_id, shop_customer_id, total as spending, sold_at as occurred_at');

        return DB::query()->fromSub($orders->unionAll($pos), 'customer_orders')
            ->groupBy('shop_id', 'shop_customer_id')
            ->selectRaw('shop_id, shop_customer_id, COUNT(*) as order_count, SUM(spending) as spending, MAX(occurred_at) as last_order_at');
    }

    private function paginate(Builder $query, array $filters): LengthAwarePaginator
    {
        return $query->paginate((int) ($filters['per_page'] ?? 20));
    }

    private function money(string $amount): string
    {
        return CartMoney::fromCents(CartMoney::toCents($amount));
    }
}
