<?php

namespace App\Services\Inventory;

use App\Enums\InventoryTransactionType;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\Notification\BusinessNotificationService;
use App\Services\Tenant\TenantContext;
use App\Support\InventoryQuantity;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly BusinessNotificationService $notifications,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<Inventory>
     */
    public function paginateCurrentShop(array $filters): LengthAwarePaginator
    {
        $shopId = $this->tenantContext->currentShopId();
        $query = Inventory::query()
            ->forShop($shopId)
            ->with(['product', 'variant']);

        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(function (Builder $query) use ($search): void {
                $query->whereHas('product', fn (Builder $product) => $product
                    ->where('name', 'like', $search)
                    ->orWhere('sku', 'like', $search)
                    ->orWhere('barcode', 'like', $search))
                    ->orWhereHas('variant', fn (Builder $variant) => $variant
                        ->where('sku', 'like', $search)
                        ->orWhere('barcode', 'like', $search));
            });
        }

        if (isset($filters['product_id'])) {
            $query->where('product_id', $filters['product_id']);
        }

        if (isset($filters['stock_status'])) {
            $this->applyStockStatus($query, $filters['stock_status']);
        }

        [$column, $direction] = $this->sort($filters['sort'] ?? 'product_id');

        return $query->orderBy($column, $direction)
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function findCurrentShopInventory(int $inventoryId): Inventory
    {
        return Inventory::query()
            ->forShop($this->tenantContext->currentShopId())
            ->with(['product', 'variant'])
            ->findOrFail($inventoryId);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<InventoryTransaction>
     */
    public function paginateCurrentShopTransactions(array $filters): LengthAwarePaginator
    {
        $query = InventoryTransaction::query()
            ->forShop($this->tenantContext->currentShopId())
            ->with(['product', 'variant', 'user']);

        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (isset($filters['product_id'])) {
            $query->where('product_id', $filters['product_id']);
        }
        if (isset($filters['reference_type'])) {
            $query->where('reference_type', $filters['reference_type']);
        }
        if (isset($filters['reference_id'])) {
            $query->where('reference_id', $filters['reference_id']);
        }

        $sort = $filters['sort'] ?? '-created_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');
        $allowed = ['created_at', 'type', 'quantity_change', 'id'];

        return $query->orderBy(in_array($column, $allowed, true) ? $column : 'created_at', $direction)
            ->orderBy('id', $direction)
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function adjustCurrentShop(array $attributes, User $actor): InventoryTransaction
    {
        $shopId = $this->tenantContext->currentShopId();
        $product = Product::query()->forShop($shopId)->findOrFail($attributes['product_id']);
        $variant = isset($attributes['product_variant_id'])
            ? ProductVariant::query()
                ->forShop($shopId)
                ->where('product_id', $product->getKey())
                ->findOrFail($attributes['product_variant_id'])
            : null;
        $type = InventoryTransactionType::from($attributes['type']);

        if ($type === InventoryTransactionType::Transfer
            && ! $actor->hasPermission('inventory.transfer', $product->shop)) {
            abort(403);
        }

        return DB::transaction(function () use ($product, $variant, $type, $attributes, $actor): InventoryTransaction {
            $transaction = $this->recordChange(
                $product,
                $variant,
                $type,
                $attributes['quantity_change'],
                $attributes['reason'],
                $actor,
                $attributes['reference_type'] ?? null,
                isset($attributes['reference_id']) ? (int) $attributes['reference_id'] : null,
                isset($attributes['reorder_level']) ? (string) $attributes['reorder_level'] : null,
            );
            $this->audit->record(
                'inventory.adjusted',
                'inventory',
                $transaction,
                $actor,
                $product->shop,
                oldValues: [
                    'quantity' => $transaction->quantity_before,
                    'reserved_quantity' => $transaction->reserved_quantity_before,
                ],
                newValues: [
                    'quantity' => $transaction->quantity_after,
                    'reserved_quantity' => $transaction->reserved_quantity_after,
                    'quantity_change' => $transaction->quantity_change,
                    'reason' => $transaction->reason,
                ],
            );

            return $transaction;
        });
    }

    public function recordChange(
        Product $product,
        ?ProductVariant $variant,
        InventoryTransactionType $type,
        string|int|float $quantityChange,
        string $reason,
        ?User $actor = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $reorderLevel = null,
    ): InventoryTransaction {
        if (in_array($type, [
            InventoryTransactionType::Reservation,
            InventoryTransactionType::ReservationRelease,
        ], true)) {
            throw ValidationException::withMessages([
                'type' => ['Use the inventory reservation methods for reservation transactions.'],
            ]);
        }

        $quantityUnits = InventoryQuantity::toUnits($quantityChange);
        $this->validateTransactionSign($type, $quantityUnits);

        return $this->mutate(
            $product,
            $variant,
            $type,
            $quantityUnits,
            0,
            $reason,
            $actor,
            $referenceType,
            $referenceId,
            $reorderLevel,
        );
    }

    public function reserve(
        Product $product,
        ?ProductVariant $variant,
        string|int|float $quantity,
        string $reason,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?User $actor = null,
    ): InventoryTransaction {
        $units = InventoryQuantity::toUnits($quantity);
        if ($units <= 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Reservation quantity must be greater than zero.'],
            ]);
        }

        return $this->mutate(
            $product,
            $variant,
            InventoryTransactionType::Reservation,
            0,
            $units,
            $reason,
            $actor,
            $referenceType,
            $referenceId,
        );
    }

    public function releaseReservation(
        Product $product,
        ?ProductVariant $variant,
        string|int|float $quantity,
        string $reason,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?User $actor = null,
    ): InventoryTransaction {
        $units = InventoryQuantity::toUnits($quantity);
        if ($units <= 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Release quantity must be greater than zero.'],
            ]);
        }

        return $this->mutate(
            $product,
            $variant,
            InventoryTransactionType::ReservationRelease,
            0,
            -$units,
            $reason,
            $actor,
            $referenceType,
            $referenceId,
            null,
            true,
        );
    }

    public function consumeReserved(
        Product $product,
        ?ProductVariant $variant,
        string|int|float $quantity,
        string $reason,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?User $actor = null,
    ): InventoryTransaction {
        $units = InventoryQuantity::toUnits($quantity);
        if ($units <= 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Sale quantity must be greater than zero.'],
            ]);
        }

        return $this->mutate(
            $product,
            $variant,
            InventoryTransactionType::Sale,
            -$units,
            -$units,
            $reason,
            $actor,
            $referenceType,
            $referenceId,
        );
    }

    private function mutate(
        Product $product,
        ?ProductVariant $variant,
        InventoryTransactionType $type,
        int $quantityChange,
        int $reservedChange,
        string $reason,
        ?User $actor,
        ?string $referenceType,
        ?int $referenceId,
        ?string $reorderLevel = null,
        bool $allowUntrackedRelease = false,
    ): InventoryTransaction {
        return DB::transaction(function () use (
            $product,
            $variant,
            $type,
            $quantityChange,
            $reservedChange,
            $reason,
            $actor,
            $referenceType,
            $referenceId,
            $reorderLevel,
            $allowUntrackedRelease,
        ): InventoryTransaction {
            if (trim($reason) === '' || mb_strlen($reason) > 500) {
                throw ValidationException::withMessages([
                    'reason' => ['A transaction reason of at most 500 characters is required.'],
                ]);
            }

            $lockedProduct = Product::withTrashed()
                ->where('shop_id', $product->shop_id)
                ->lockForUpdate()
                ->findOrFail($product->getKey());

            if ($variant !== null) {
                $variant = ProductVariant::withTrashed()
                    ->where('shop_id', $lockedProduct->shop_id)
                    ->where('product_id', $lockedProduct->getKey())
                    ->lockForUpdate()
                    ->findOrFail($variant->getKey());
                if (! $variant->track_inventory && ! $allowUntrackedRelease) {
                    throw ValidationException::withMessages([
                        'product_variant_id' => ['Inventory tracking is disabled for this variant.'],
                    ]);
                }
            } elseif (! $lockedProduct->track_inventory && ! $allowUntrackedRelease) {
                throw ValidationException::withMessages([
                    'product_id' => ['Inventory tracking is disabled for this product.'],
                ]);
            } elseif (! $allowUntrackedRelease && $lockedProduct->variantsIncludingDeleted()->exists()) {
                throw ValidationException::withMessages([
                    'product_variant_id' => ['Select a variant for this product.'],
                ]);
            }

            $inventoryQuery = Inventory::query()
                ->where('shop_id', $lockedProduct->shop_id)
                ->where('product_id', $lockedProduct->getKey());
            $variant
                ? $inventoryQuery->where('product_variant_id', $variant->getKey())
                : $inventoryQuery->whereNull('product_variant_id');

            $inventory = $inventoryQuery->lockForUpdate()->first();
            if ($reorderLevel !== null && InventoryQuantity::toUnits($reorderLevel) < 0) {
                throw ValidationException::withMessages([
                    'reorder_level' => ['Reorder level cannot be negative.'],
                ]);
            }
            if (! $inventory) {
                $inventory = Inventory::query()->create([
                    'shop_id' => $lockedProduct->shop_id,
                    'product_id' => $lockedProduct->getKey(),
                    'product_variant_id' => $variant?->getKey(),
                    'quantity' => '0.000',
                    'reserved_quantity' => '0.000',
                    'reorder_level' => $reorderLevel ?? '0.000',
                ]);
            } elseif ($reorderLevel !== null) {
                $inventory->reorder_level = $reorderLevel;
            }

            $quantityBefore = InventoryQuantity::toUnits($inventory->quantity);
            $reservedBefore = InventoryQuantity::toUnits($inventory->reserved_quantity);
            $quantityAfter = $quantityBefore + $quantityChange;
            $reservedAfter = $reservedBefore + $reservedChange;
            $allowBackorder = $variant?->allow_backorder ?? $lockedProduct->allow_backorder;
            if ($reservedAfter < 0) {
                throw ValidationException::withMessages([
                    'quantity_change' => ['Reserved quantity cannot become negative.'],
                ]);
            }
            if (! $allowBackorder && ($quantityAfter < 0 || $quantityAfter - $reservedAfter < 0)) {
                throw ValidationException::withMessages([
                    'quantity_change' => ['This change would make available stock negative.'],
                ]);
            }
            if ($type === InventoryTransactionType::Reservation
                && ! $allowBackorder
                && $reservedAfter > $quantityAfter) {
                throw ValidationException::withMessages([
                    'quantity_change' => ['Reservation exceeds available stock.'],
                ]);
            }

            $inventory->quantity = InventoryQuantity::fromUnits($quantityAfter);
            $inventory->reserved_quantity = InventoryQuantity::fromUnits($reservedAfter);
            $inventory->save();
            $availableBefore = $quantityBefore - $reservedBefore;
            $availableAfter = $quantityAfter - $reservedAfter;
            $reorderUnits = InventoryQuantity::toUnits($inventory->reorder_level);
            if ($availableBefore > $reorderUnits && $availableAfter <= $reorderUnits) {
                $shop = $lockedProduct->shop;
                $this->notifications->notifyShopTeam(
                    $shop,
                    'low_stock',
                    'Low stock alert',
                    "Available stock for {$lockedProduct->name} has reached {$inventory->available_quantity}.",
                    context: [
                        'product_id' => $lockedProduct->getKey(),
                        'variant_id' => $variant?->getKey(),
                        'available_quantity' => $inventory->available_quantity,
                        'reorder_level' => $inventory->reorder_level,
                    ],
                );
            }

            return $inventory->transactions()->create([
                'shop_id' => $lockedProduct->shop_id,
                'product_id' => $lockedProduct->getKey(),
                'product_variant_id' => $variant?->getKey(),
                'type' => $type,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'quantity_before' => InventoryQuantity::fromUnits($quantityBefore),
                'quantity_change' => InventoryQuantity::fromUnits($quantityChange),
                'quantity_after' => InventoryQuantity::fromUnits($quantityAfter),
                'reserved_quantity_before' => InventoryQuantity::fromUnits($reservedBefore),
                'reserved_quantity_change' => InventoryQuantity::fromUnits($reservedChange),
                'reserved_quantity_after' => InventoryQuantity::fromUnits($reservedAfter),
                'reason' => $reason,
                'user_id' => $actor?->getKey(),
            ]);
        });
    }

    private function validateTransactionSign(InventoryTransactionType $type, int $quantity): void
    {
        $valid = match ($type) {
            InventoryTransactionType::Purchase,
            InventoryTransactionType::Return,
            InventoryTransactionType::OpeningStock => $quantity > 0,
            InventoryTransactionType::Sale,
            InventoryTransactionType::Damage => $quantity < 0,
            InventoryTransactionType::Adjustment,
            InventoryTransactionType::Transfer => $quantity !== 0,
            default => false,
        };

        if (! $valid) {
            throw ValidationException::withMessages([
                'quantity_change' => ['The quantity change sign is invalid for this transaction type.'],
            ]);
        }
    }

    private function applyStockStatus(Builder $query, string $status): void
    {
        match ($status) {
            'out_of_stock' => $query->whereRaw('(quantity - reserved_quantity) <= 0'),
            'low_stock' => $query->whereRaw('(quantity - reserved_quantity) > 0')
                ->whereRaw('(quantity - reserved_quantity) <= reorder_level'),
            'in_stock' => $query->whereRaw('(quantity - reserved_quantity) > reorder_level'),
        };
    }

    /**
     * @return array{string, string}
     */
    private function sort(string $sort): array
    {
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');
        $allowed = ['product_id', 'quantity', 'reserved_quantity', 'reorder_level', 'created_at'];

        return [in_array($column, $allowed, true) ? $column : 'product_id', $direction];
    }
}
