<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class OrderItem extends Model
{
    protected $fillable = [
        'shop_id',
        'order_id',
        'product_id',
        'product_variant_id',
        'product_name',
        'sku',
        'variant_options',
        'quantity',
        'unit_price',
        'cost_price',
        'discount',
        'subtotal',
    ];

    protected function casts(): array
    {
        return [
            'variant_options' => 'array',
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'discount' => 'decimal:2',
            'subtotal' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Order item snapshots are immutable.');
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
