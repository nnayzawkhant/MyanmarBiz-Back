<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductVariant extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'shop_id',
        'product_id',
        'sku',
        'barcode',
        'price',
        'cost_price',
        'compare_price',
        'track_inventory',
        'allow_backorder',
        'weight',
        'attributes',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'compare_price' => 'decimal:2',
            'weight' => 'decimal:3',
            'track_inventory' => 'boolean',
            'allow_backorder' => 'boolean',
            'attributes' => 'array',
        ];
    }

    public function getStockQuantityAttribute(): string
    {
        return $this->inventory?->quantity ?? '0.000';
    }

    public function getReservedQuantityAttribute(): string
    {
        return $this->inventory?->reserved_quantity ?? '0.000';
    }

    public function getAvailableQuantityAttribute(): string
    {
        return $this->inventory?->available_quantity ?? '0.000';
    }

    public function getStockStatusAttribute(): string
    {
        return $this->inventory?->stock_status ?? 'out_of_stock';
    }

    public function scopeForShop(Builder $query, int $shopId): Builder
    {
        return $query->where('shop_id', $shopId);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function optionValues(): HasMany
    {
        return $this->hasMany(ProductVariantOptionValue::class)->with('option');
    }

    public function inventory(): HasOne
    {
        return $this->hasOne(Inventory::class, 'product_variant_id');
    }

    public function cartItems(): HasMany
    {
        return $this->hasMany(CartItem::class, 'product_variant_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'product_variant_id');
    }

    public function scopePurchasable(Builder $query): Builder
    {
        return $query->where('status', 'active')
            ->where(function (Builder $query): void {
                $query->where('track_inventory', false)
                    ->orWhere('allow_backorder', true)
                    ->orWhereHas('inventory', fn (Builder $inventory) => $inventory
                        ->whereRaw('quantity > reserved_quantity'));
            });
    }
}
