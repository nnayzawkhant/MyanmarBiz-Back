<?php

namespace App\Models;

use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Inventory extends Model
{
    protected $fillable = [
        'shop_id',
        'product_id',
        'product_variant_id',
        'quantity',
        'reserved_quantity',
        'reorder_level',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'reserved_quantity' => 'decimal:3',
            'reorder_level' => 'decimal:3',
        ];
    }

    public function getAvailableQuantityAttribute(): string
    {
        return InventoryQuantity::fromUnits(
            InventoryQuantity::toUnits($this->getRawOriginal('quantity') ?? '0')
                - InventoryQuantity::toUnits($this->getRawOriginal('reserved_quantity') ?? '0'),
        );
    }

    public function getStockStatusAttribute(): string
    {
        $available = InventoryQuantity::toUnits($this->available_quantity);
        $reorderLevel = InventoryQuantity::toUnits($this->getRawOriginal('reorder_level') ?? '0');

        return $available <= 0
            ? 'out_of_stock'
            : ($available <= $reorderLevel ? 'low_stock' : 'in_stock');
    }

    public function scopeForShop(Builder $query, int $shopId): Builder
    {
        return $query->where('shop_id', $shopId);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(InventoryTransaction::class);
    }
}
