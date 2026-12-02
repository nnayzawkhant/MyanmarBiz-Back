<?php

namespace App\Services\Customer;

use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerNote;
use App\Models\CustomerTag;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Services\Tenant\TenantContext;
use App\Services\Tenant\TenantQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerService
{
    private const VIP_SPENDING_THRESHOLD = '100000.00';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly TenantQuery $tenantQuery,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<ShopCustomer>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = $this->tenantQuery->forCurrentTenant(ShopCustomer::query())
            ->with(['customer', 'addresses', 'tags']);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['phone'])) {
            $query->where('phone', 'like', '%'.$filters['phone'].'%');
        }
        if (isset($filters['tag'])) {
            $query->whereHas('tags', fn (Builder $tags) => $tags->where('name', $filters['tag']));
        }
        if (isset($filters['segment'])) {
            $this->applySegment($query, $filters['segment']);
        }
        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', $search)
                    ->orWhere('phone', 'like', $search)
                    ->orWhere('email', 'like', $search)
                    ->orWhere('customer_code', 'like', $search);
            });
        }

        [$column, $direction] = $this->sort($filters['sort'] ?? 'name');

        return $query->orderBy($column, $direction)
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @return array<string, int|string>
     */
    public function summary(): array
    {
        $summary = $this->tenantQuery->forCurrentTenant(ShopCustomer::query())
            ->selectRaw('COUNT(*) as customers_count')
            ->selectRaw("SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_count")
            ->selectRaw('COALESCE(SUM(total_orders), 0) as total_orders')
            ->firstOrFail();
        $spendingCents = 0;
        $this->tenantQuery->forCurrentTenant(ShopCustomer::query())
            ->select('total_spending')
            ->orderBy('id')
            ->chunk(500, function ($customers) use (&$spendingCents): void {
                foreach ($customers as $customer) {
                    $spendingCents += $this->toCents((string) $customer->total_spending);
                }
            });

        return [
            'customers_count' => (int) $summary->customers_count,
            'active_count' => (int) $summary->active_count,
            'total_orders' => (int) $summary->total_orders,
            'total_spending' => sprintf('%d.%02d', intdiv($spendingCents, 100), $spendingCents % 100),
            'vip_spending_threshold' => self::VIP_SPENDING_THRESHOLD,
        ];
    }

    public function find(int $id): ShopCustomer
    {
        return $this->tenantQuery->forCurrentTenant(ShopCustomer::query())
            ->with(['customer', 'addresses', 'tags', 'notes.author'])
            ->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): ShopCustomer
    {
        return DB::transaction(function () use ($attributes): ShopCustomer {
            $shopId = $this->tenantContext->currentShopId();
            $user = isset($attributes['user_id'])
                ? User::query()->findOrFail($attributes['user_id'])
                : null;

            if ($user) {
                $customer = Customer::withTrashed()->firstOrNew(['user_id' => $user->getKey()]);
                if ($customer->exists && $customer->trashed()) {
                    $customer->restore();
                }
                if (! $customer->exists) {
                    $customer->save();
                }
            } else {
                $customer = Customer::query()->create();
            }

            if (ShopCustomer::withTrashed()
                ->where('shop_id', $shopId)
                ->where('customer_id', $customer->getKey())
                ->exists()) {
                throw ValidationException::withMessages([
                    'user_id' => ['This customer already belongs to the current shop.'],
                ]);
            }

            $profile = [
                'shop_id' => $shopId,
                'customer_id' => $customer->getKey(),
                'customer_code' => $this->newCode($shopId),
                'name' => $attributes['name'] ?? $user?->name,
                'phone' => $attributes['phone'] ?? $user?->phone,
                'email' => $attributes['email'] ?? $user?->email,
                'address' => $attributes['address'] ?? null,
                'status' => $attributes['status'] ?? 'active',
                'total_orders' => 0,
                'total_spending' => '0.00',
                'last_order_at' => null,
            ];
            if (! is_string($profile['name']) || trim($profile['name']) === '') {
                throw ValidationException::withMessages([
                    'name' => ['A customer name is required.'],
                ]);
            }

            return ShopCustomer::query()->create($profile)->load(['customer', 'addresses', 'tags']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(ShopCustomer $customer, array $attributes): ShopCustomer
    {
        $this->assertCurrentShop($customer);
        $customer->fill($attributes)->save();

        return $customer->refresh()->load(['customer', 'addresses', 'tags']);
    }

    /**
     * @return Collection<int, CustomerAddress>
     */
    public function addresses(ShopCustomer $customer)
    {
        $this->assertCurrentShop($customer);

        return $customer->addresses()->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createAddress(ShopCustomer $customer, array $attributes): CustomerAddress
    {
        $this->assertCurrentShop($customer);

        return DB::transaction(function () use ($customer, $attributes): CustomerAddress {
            $lockedCustomer = ShopCustomer::query()
                ->forShop((int) $customer->shop_id)
                ->lockForUpdate()
                ->findOrFail($customer->getKey());

            if (($attributes['is_default'] ?? false) === true) {
                $lockedCustomer->addresses()->update(['is_default' => false]);
            }

            return $lockedCustomer->addresses()->create([
                ...$attributes,
                'shop_id' => $lockedCustomer->shop_id,
                'label' => $attributes['label'] ?? 'home',
                'country' => strtoupper($attributes['country'] ?? 'MM'),
                'is_default' => $attributes['is_default'] ?? false,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateAddress(
        ShopCustomer $customer,
        int $addressId,
        array $attributes,
    ): CustomerAddress {
        $this->assertCurrentShop($customer);

        return DB::transaction(function () use ($customer, $addressId, $attributes): CustomerAddress {
            $lockedCustomer = ShopCustomer::query()
                ->forShop((int) $customer->shop_id)
                ->lockForUpdate()
                ->findOrFail($customer->getKey());
            $address = $lockedCustomer->addresses()->findOrFail($addressId);

            if (($attributes['is_default'] ?? false) === true) {
                $lockedCustomer->addresses()->whereKeyNot($address->getKey())->update(['is_default' => false]);
            }

            $address->fill($attributes)->save();

            return $address->refresh();
        });
    }

    public function deleteAddress(ShopCustomer $customer, int $addressId): void
    {
        $this->assertCurrentShop($customer);
        $customer->addresses()->findOrFail($addressId)->delete();
    }

    /**
     * @return Collection<int, CustomerTag>
     */
    public function tags(ShopCustomer $customer)
    {
        $this->assertCurrentShop($customer);

        return $customer->tags()->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createTag(ShopCustomer $customer, array $attributes): CustomerTag
    {
        $this->assertCurrentShop($customer);

        if ($customer->tags()->where('name', trim($attributes['name']))->exists()) {
            throw ValidationException::withMessages([
                'name' => ['This customer already has the selected tag.'],
            ]);
        }

        return $customer->tags()->create([
            ...$attributes,
            'shop_id' => $customer->shop_id,
            'name' => trim($attributes['name']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateTag(ShopCustomer $customer, int $tagId, array $attributes): CustomerTag
    {
        $this->assertCurrentShop($customer);

        $tag = $customer->tags()->findOrFail($tagId);
        $name = isset($attributes['name']) ? trim($attributes['name']) : $tag->name;
        if ($customer->tags()->where('name', $name)->whereKeyNot($tag->getKey())->exists()) {
            throw ValidationException::withMessages([
                'name' => ['This customer already has the selected tag.'],
            ]);
        }
        $tag->fill([
            ...$attributes,
            'name' => $name,
        ])->save();

        return $tag->refresh();
    }

    public function deleteTag(ShopCustomer $customer, int $tagId): void
    {
        $this->assertCurrentShop($customer);
        $customer->tags()->findOrFail($tagId)->delete();
    }

    /**
     * @return Collection<int, CustomerNote>
     */
    public function notes(ShopCustomer $customer)
    {
        $this->assertCurrentShop($customer);

        return $customer->notes()->with('author')->get();
    }

    public function createNote(ShopCustomer $customer, string $note, User $author): CustomerNote
    {
        $this->assertCurrentShop($customer);

        return $customer->notes()->create([
            'shop_id' => $customer->shop_id,
            'created_by' => $author->getKey(),
            'note' => $note,
        ])->load('author');
    }

    public function deleteNote(ShopCustomer $customer, int $noteId): void
    {
        $this->assertCurrentShop($customer);
        $customer->notes()->findOrFail($noteId)->delete();
    }

    public function recordCompletedOrder(
        ShopCustomer $customer,
        string $orderTotal,
        \DateTimeInterface $orderedAt,
    ): ShopCustomer {
        $this->assertCurrentShop($customer);

        return DB::transaction(function () use ($customer, $orderTotal, $orderedAt): ShopCustomer {
            $locked = ShopCustomer::query()
                ->forShop((int) $customer->shop_id)
                ->lockForUpdate()
                ->findOrFail($customer->getKey());
            $spendingCents = $this->toCents((string) $locked->total_spending)
                + $this->toCents($orderTotal);
            $locked->total_orders++;
            $locked->total_spending = sprintf('%d.%02d', intdiv($spendingCents, 100), $spendingCents % 100);
            $locked->last_order_at = Carbon::instance($orderedAt);
            $locked->save();

            return $locked->refresh();
        });
    }

    private function applySegment(Builder $query, string $segment): void
    {
        match ($segment) {
            'new' => $query->where('total_orders', '<=', 1)
                ->where(function (Builder $lastOrder): void {
                    $lastOrder->whereNull('last_order_at')
                        ->orWhere('last_order_at', '>=', now()->subDays(90));
                }),
            'repeat' => $query->where('total_orders', '>', 1)
                ->where('total_spending', '<', self::VIP_SPENDING_THRESHOLD)
                ->where('last_order_at', '>=', now()->subDays(90)),
            'vip' => $query->where('total_spending', '>=', self::VIP_SPENDING_THRESHOLD),
            'at_risk' => $query->where('total_orders', '>', 0)
                ->where('total_spending', '<', self::VIP_SPENDING_THRESHOLD)
                ->where(function (Builder $lastOrder): void {
                    $lastOrder->whereNull('last_order_at')
                        ->orWhere('last_order_at', '<', now()->subDays(90));
                }),
        };
    }

    private function newCode(int $shopId): string
    {
        do {
            $code = 'C-'.Str::upper(Str::random(10));
        } while (ShopCustomer::withTrashed()
            ->where('shop_id', $shopId)
            ->where('customer_code', $code)
            ->exists());

        return $code;
    }

    private function assertCurrentShop(ShopCustomer $customer): void
    {
        abort_unless(
            (int) $customer->shop_id === $this->tenantContext->currentShopId(),
            404,
        );
    }

    private function toCents(string $amount): int
    {
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
            throw ValidationException::withMessages([
                'total_spending' => ['Order totals must be non-negative with at most two decimal places.'],
            ]);
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    /**
     * @return array{string, string}
     */
    private function sort(string $sort): array
    {
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');
        $allowed = [
            'name', 'customer_code', 'total_orders', 'total_spending',
            'last_order_at', 'created_at',
        ];

        return [in_array($column, $allowed, true) ? $column : 'name', $direction];
    }
}
