<?php

namespace App\Services\Expense;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Shop;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Support\CartMoney;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseService
{
    public function __construct(private readonly AuditService $auditService) {}

    /**
     * @return list<ExpenseCategory>
     */
    public function categories(Shop $shop): array
    {
        $this->ensureDefaultCategories($shop);

        return ExpenseCategory::query()
            ->where('shop_id', $shop->getKey())
            ->orderBy('name')
            ->get()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<Expense>
     */
    public function paginate(Shop $shop, array $filters): LengthAwarePaginator
    {
        $this->ensureDefaultCategories($shop);
        $query = Expense::query()
            ->forShop((int) $shop->getKey())
            ->with(['category', 'attachment', 'creator']);

        if (isset($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }
        if (isset($filters['month'])) {
            [$start, $end] = $this->monthRange($filters['month']);
            $query->whereBetween('expense_date', [$start->toDateString(), $end->toDateString()]);
        }
        if (isset($filters['from_date'])) {
            $query->whereDate('expense_date', '>=', $filters['from_date']);
        }
        if (isset($filters['to_date'])) {
            $query->whereDate('expense_date', '<=', $filters['to_date']);
        }
        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn (Builder $builder) => $builder
                ->where('title', 'like', $search)
                ->orWhere('description', 'like', $search));
        }

        $sort = $filters['sort'] ?? '-expense_date';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');
        $column = in_array($column, ['expense_date', 'title', 'amount', 'created_at'], true)
            ? $column
            : 'expense_date';

        return $query->orderBy($column, $direction)
            ->orderBy('id', $direction)
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function find(Shop $shop, int $expenseId): Expense
    {
        return Expense::query()
            ->forShop((int) $shop->getKey())
            ->with(['category', 'attachment', 'creator'])
            ->findOrFail($expenseId);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(Shop $shop, User $actor, array $attributes): Expense
    {
        return DB::transaction(function () use ($shop, $actor, $attributes): Expense {
            $this->ensureDefaultCategories($shop);
            $this->validateReferences($shop, $attributes);
            $expense = Expense::query()->create([
                ...$this->expenseAttributes($attributes),
                'shop_id' => $shop->getKey(),
                'created_by' => $actor->getKey(),
            ]);
            $this->audit($shop, $actor, 'expense.created', $expense, null, $this->snapshot($expense));

            return $this->find($shop, (int) $expense->getKey());
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Shop $shop, Expense $expense, User $actor, array $attributes): Expense
    {
        return DB::transaction(function () use ($shop, $expense, $actor, $attributes): Expense {
            $locked = Expense::query()
                ->forShop((int) $shop->getKey())
                ->lockForUpdate()
                ->findOrFail($expense->getKey());
            $this->validateReferences($shop, $attributes);
            $before = $this->snapshot($locked);
            $locked->fill($this->expenseAttributes($attributes));
            $locked->save();
            $this->audit($shop, $actor, 'expense.updated', $locked, $before, $this->snapshot($locked));

            return $this->find($shop, (int) $locked->getKey());
        });
    }

    public function delete(Shop $shop, Expense $expense, User $actor): void
    {
        DB::transaction(function () use ($shop, $expense, $actor): void {
            $locked = Expense::query()
                ->forShop((int) $shop->getKey())
                ->lockForUpdate()
                ->findOrFail($expense->getKey());
            $before = $this->snapshot($locked);
            $locked->delete();
            $this->audit($shop, $actor, 'expense.deleted', $locked, $before, null);
        });
    }

    /**
     * @return array{month: string, total: string, expense_count: int, categories: list<array{category_id: int, name: string, amount: string, expense_count: int}>}
     */
    public function monthlySummary(Shop $shop, ?string $month): array
    {
        $month ??= now()->format('Y-m');
        [$start, $end] = $this->monthRange($month);
        $expenses = Expense::query()
            ->forShop((int) $shop->getKey())
            ->whereBetween('expense_date', [$start->toDateString(), $end->toDateString()])
            ->with('category:id,name')
            ->get(['id', 'category_id', 'amount']);
        $grouped = $expenses->groupBy('category_id')
            ->map(function ($items, $categoryId): array {
                return [
                    'category_id' => (int) $categoryId,
                    'name' => $items->first()->category->name,
                    'amount' => CartMoney::sum($items->pluck('amount')->all()),
                    'expense_count' => $items->count(),
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();

        return [
            'month' => $month,
            'total' => CartMoney::sum($expenses->pluck('amount')->all()),
            'expense_count' => $expenses->count(),
            'categories' => $grouped,
        ];
    }

    /**
     * @return array<string, string|int|bool|null>
     */
    public function monthlyProfit(Shop $shop, ?string $month): array
    {
        $month ??= now()->format('Y-m');
        [$start, $end] = $this->monthRange($month);
        $from = $start->startOfDay();
        $through = $end->endOfDay();

        $orders = DB::table('order_items')
            ->join('orders', function ($join): void {
                $join->on('orders.id', '=', 'order_items.order_id')
                    ->on('orders.shop_id', '=', 'order_items.shop_id');
            })
            ->where('orders.shop_id', $shop->getKey())
            ->whereIn('orders.status', ['delivered', 'completed'])
            ->whereBetween('orders.placed_at', [$from, $through])
            ->get([
                'order_items.subtotal',
                'order_items.discount',
                'order_items.quantity',
                'order_items.cost_price',
            ]);
        $posItems = DB::table('pos_sale_items')
            ->join('pos_sales', function ($join): void {
                $join->on('pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
                    ->on('pos_sales.shop_id', '=', 'pos_sale_items.shop_id');
            })
            ->where('pos_sales.shop_id', $shop->getKey())
            ->where('pos_sales.status', 'completed')
            ->whereBetween('pos_sales.sold_at', [$from, $through])
            ->get([
                'pos_sale_items.subtotal',
                'pos_sale_items.discount',
                'pos_sale_items.quantity',
                'pos_sale_items.cost_price',
            ]);
        $sales = $orders->concat($posItems);

        $revenueCents = 0;
        $cogsCents = 0;
        $missingCostSnapshots = 0;
        foreach ($sales as $line) {
            $revenueCents += CartMoney::toCents((string) $line->subtotal)
                - CartMoney::toCents((string) ($line->discount ?? '0.00'));
            if ($line->cost_price === null) {
                $missingCostSnapshots++;

                continue;
            }
            $cogsCents += CartMoney::toCents(CartMoney::lineTotal(
                (string) $line->cost_price,
                (string) $line->quantity,
            ));
        }

        $expenseCents = CartMoney::toCents(
            Expense::query()
                ->forShop((int) $shop->getKey())
                ->whereBetween('expense_date', [$start->toDateString(), $end->toDateString()])
                ->sum('amount'),
        );
        $complete = $missingCostSnapshots === 0;

        return [
            'month' => $month,
            'revenue' => CartMoney::fromCents($revenueCents),
            'cost_of_goods_sold' => $complete ? CartMoney::fromCents($cogsCents) : null,
            'known_cost_of_goods_sold' => CartMoney::fromCents($cogsCents),
            'operating_expenses' => CartMoney::fromCents($expenseCents),
            'gross_profit' => $complete ? CartMoney::fromCents($revenueCents - $cogsCents) : null,
            'net_profit' => $complete ? CartMoney::fromCents($revenueCents - $cogsCents - $expenseCents) : null,
            'profit_complete' => $complete,
            'missing_cost_snapshot_lines' => $missingCostSnapshots,
        ];
    }

    private function ensureDefaultCategories(Shop $shop): void
    {
        $now = now();
        $rows = [];
        foreach (ExpenseCategory::DEFAULTS as $slug => $name) {
            $rows[] = [
                'shop_id' => $shop->getKey(),
                'name' => $name,
                'slug' => $slug,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('expense_categories')->insertOrIgnore($rows);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function validateReferences(Shop $shop, array $attributes): void
    {
        if (isset($attributes['category_id'])) {
            $categoryExists = ExpenseCategory::query()
                ->where('shop_id', $shop->getKey())
                ->whereKey($attributes['category_id'])
                ->exists();
            if (! $categoryExists) {
                throw ValidationException::withMessages([
                    'category_id' => ['The selected expense category does not belong to this shop.'],
                ]);
            }
        }

        if (array_key_exists('attachment_file_id', $attributes) && $attributes['attachment_file_id'] !== null) {
            $file = StoredFile::query()
                ->where('shop_id', $shop->getKey())
                ->whereKey($attributes['attachment_file_id'])
                ->first();
            if (! $file
                || $file->category !== FileCategory::ExpenseDocument
                || $file->visibility !== FileVisibility::Private) {
                throw ValidationException::withMessages([
                    'attachment_file_id' => ['The attachment must be a private expense document uploaded for this shop.'],
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function expenseAttributes(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip([
            'category_id',
            'title',
            'amount',
            'expense_date',
            'payment_method',
            'description',
            'attachment_file_id',
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Expense $expense): array
    {
        return [
            'category_id' => $expense->category_id,
            'title' => $expense->title,
            'amount' => $expense->amount,
            'expense_date' => $expense->expense_date?->toDateString(),
            'payment_method' => $expense->payment_method,
            'attachment_file_id' => $expense->attachment_file_id,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    private function audit(Shop $shop, User $actor, string $action, Expense $expense, ?array $old, ?array $new): void
    {
        $this->auditService->record($action, 'expenses', $expense, $actor, $shop, $old, $new);
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function monthRange(string $month): array
    {
        if (! preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month)) {
            throw ValidationException::withMessages([
                'month' => ['The month must use YYYY-MM format.'],
            ]);
        }

        $date = CarbonImmutable::createFromFormat('!Y-m', $month);
        if (! $date || $date->format('Y-m') !== $month) {
            throw ValidationException::withMessages([
                'month' => ['The month must use YYYY-MM format.'],
            ]);
        }

        return [$date->startOfMonth(), $date->endOfMonth()];
    }
}
