<?php

namespace App\Services\Discount;

use App\Models\Category;
use App\Models\Discount;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DiscountService
{
    public function __construct(private readonly AuditService $auditService) {}

    /** @param array<string, mixed> $filters
     * @return LengthAwarePaginator<Discount>
     */
    public function paginate(Shop $shop, array $filters): LengthAwarePaginator
    {
        $query = Discount::query()
            ->where('shop_id', $shop->getKey())
            ->with(['products', 'categories', 'customers']);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $search)
                ->orWhere('code', 'like', $search));
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function find(Shop $shop, int $discountId): Discount
    {
        return Discount::query()
            ->where('shop_id', $shop->getKey())
            ->with(['products', 'categories', 'customers'])
            ->findOrFail($discountId);
    }

    /** @param array<string, mixed> $attributes */
    public function create(Shop $shop, User $actor, array $attributes): Discount
    {
        return DB::transaction(function () use ($shop, $actor, $attributes): Discount {
            $this->validateSelectedRecords($shop, $attributes);
            $discount = Discount::query()->create([
                ...$this->discountAttributes($attributes),
                'shop_id' => $shop->getKey(),
            ]);
            $this->syncSelections($shop, $discount, $attributes);
            $this->audit($shop, $actor, 'discount.created', $discount, null, $this->snapshot($discount));

            return $this->find($shop, (int) $discount->getKey());
        });
    }

    /** @param array<string, mixed> $attributes */
    public function update(Shop $shop, Discount $discount, User $actor, array $attributes): Discount
    {
        return DB::transaction(function () use ($shop, $discount, $actor, $attributes): Discount {
            $locked = Discount::query()
                ->where('shop_id', $shop->getKey())
                ->lockForUpdate()
                ->findOrFail($discount->getKey());
            $this->validateSelectedRecords($shop, $attributes);
            $old = $this->snapshot($locked);

            $effectiveStart = $attributes['start_at'] ?? $locked->start_at;
            $effectiveEnd = $attributes['end_at'] ?? $locked->end_at;
            if ($effectiveStart && $effectiveEnd
                && Carbon::parse($effectiveStart)->greaterThanOrEqualTo($effectiveEnd)) {
                throw ValidationException::withMessages([
                    'end_at' => ['The end date must be later than the start date.'],
                ]);
            }

            if (isset($attributes['usage_limit'])
                && $attributes['usage_limit'] !== null
                && (int) $attributes['usage_limit'] < $locked->usage_count) {
                throw ValidationException::withMessages([
                    'usage_limit' => ['Usage limit cannot be lower than the number of redemptions already recorded.'],
                ]);
            }

            $locked->fill($this->discountAttributes($attributes));
            $locked->save();
            $this->syncSelections($shop, $locked, $attributes);
            $this->audit($shop, $actor, 'discount.updated', $locked, $old, $this->snapshot($locked));

            return $this->find($shop, (int) $locked->getKey());
        });
    }

    public function delete(Shop $shop, Discount $discount, User $actor): void
    {
        DB::transaction(function () use ($shop, $discount, $actor): void {
            $locked = Discount::query()
                ->where('shop_id', $shop->getKey())
                ->lockForUpdate()
                ->findOrFail($discount->getKey());
            $old = $this->snapshot($locked);
            $locked->delete();
            $this->audit($shop, $actor, 'discount.deleted', $locked, $old, null);
        });
    }

    /** @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function discountAttributes(array $attributes): array
    {
        $values = array_intersect_key($attributes, array_flip([
            'name',
            'code',
            'type',
            'value',
            'minimum_order_amount',
            'maximum_discount_amount',
            'start_at',
            'end_at',
            'usage_limit',
            'customer_limit',
            'status',
        ]));

        foreach ([
            'minimum_order_amount' => 'minimum_subtotal',
            'maximum_discount_amount' => 'maximum_discount',
            'start_at' => 'starts_at',
            'end_at' => 'ends_at',
            'customer_limit' => 'per_customer_limit',
        ] as $new => $legacy) {
            if (array_key_exists($new, $values)) {
                $values[$legacy] = $values[$new];
            }
        }
        if (array_key_exists('code', $values)) {
            $values['code'] = mb_strtoupper(trim((string) $values['code']));
        }
        if (isset($values['start_at'], $values['end_at'])) {
            if (Carbon::parse($values['start_at'])->greaterThanOrEqualTo($values['end_at'])) {
                throw ValidationException::withMessages([
                    'end_at' => ['The end date must be later than the start date.'],
                ]);
            }
        }
        if (($values['type'] ?? null) === 'percentage'
            && isset($values['value'])
            && (float) $values['value'] > 100) {
            throw ValidationException::withMessages([
                'value' => ['A percentage discount cannot exceed 100 percent.'],
            ]);
        }

        return $values;
    }

    /** @param array<string, mixed> $attributes */
    private function validateSelectedRecords(Shop $shop, array $attributes): void
    {
        foreach ([
            'product_ids' => [Product::class, 'products'],
            'category_ids' => [Category::class, 'categories'],
        ] as $key => [$model, $table]) {
            if (! array_key_exists($key, $attributes)) {
                continue;
            }

            $ids = array_map('intval', $attributes[$key] ?? []);
            $validCount = $model::query()
                ->where('shop_id', $shop->getKey())
                ->whereIn('id', $ids)
                ->count();
            if ($validCount !== count(array_unique($ids))) {
                throw ValidationException::withMessages([
                    $key => ["Every selected {$table} entry must belong to this shop."],
                ]);
            }
        }

        if (array_key_exists('customer_ids', $attributes)) {
            $ids = array_map('intval', $attributes['customer_ids'] ?? []);
            $validCount = DB::table('shop_customers')
                ->where('shop_id', $shop->getKey())
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->whereIn('customer_id', $ids)
                ->distinct()
                ->count('customer_id');
            if ($validCount !== count(array_unique($ids))) {
                throw ValidationException::withMessages([
                    'customer_ids' => ['Every selected customer must have an active relationship with this shop.'],
                ]);
            }
        }
    }

    /** @param array<string, mixed> $attributes */
    private function syncSelections(Shop $shop, Discount $discount, array $attributes): void
    {
        foreach ([
            'product_ids' => ['discount_products', 'product_id'],
            'category_ids' => ['discount_categories', 'category_id'],
            'customer_ids' => ['discount_customers', 'customer_id'],
        ] as $key => [$table, $column]) {
            if (! array_key_exists($key, $attributes)) {
                continue;
            }

            DB::table($table)
                ->where('shop_id', $shop->getKey())
                ->where('discount_id', $discount->getKey())
                ->delete();
            $rows = [];
            foreach (array_unique(array_map('intval', $attributes[$key] ?? [])) as $id) {
                $rows[] = [
                    'shop_id' => $shop->getKey(),
                    'discount_id' => $discount->getKey(),
                    $column => $id,
                ];
            }
            if ($rows !== []) {
                DB::table($table)->insert($rows);
            }
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(Discount $discount): array
    {
        return [
            'name' => $discount->name,
            'code' => $discount->code,
            'type' => $discount->type,
            'value' => $discount->value,
            'status' => $discount->status,
            'usage_count' => $discount->usage_count,
        ];
    }

    private function audit(
        Shop $shop,
        User $actor,
        string $action,
        Discount $discount,
        ?array $old,
        ?array $new,
    ): void {
        $this->auditService->record($action, 'discounts', $discount, $actor, $shop, $old, $new);
    }
}
