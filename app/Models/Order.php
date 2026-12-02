<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class Order extends Model
{
    protected $fillable = [
        'shop_id',
        'customer_id',
        'shop_customer_id',
        'discount_id',
        'order_number',
        'status',
        'payment_status',
        'payment_method',
        'currency',
        'subtotal',
        'discount_total',
        'shipping_fee',
        'tax_total',
        'total',
        'discount_code',
        'shipping_address',
        'customer_name',
        'customer_phone',
        'customer_email',
        'customer_note',
        'placed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'shipping_address' => 'array',
            'placed_at' => 'datetime',
        ];
    }

    public function scopeForShop(Builder $query, int $shopId): Builder
    {
        return $query->where('shop_id', $shopId);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function shopCustomer(): BelongsTo
    {
        return $this->belongsTo(ShopCustomer::class);
    }

    public function discount(): BelongsTo
    {
        return $this->belongsTo(Discount::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    public function checkoutIdempotencies(): HasMany
    {
        return $this->hasMany(CheckoutIdempotency::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    protected static function booted(): void
    {
        static::updating(function (Order $order): void {
            $immutable = [
                'shop_id',
                'customer_id',
                'shop_customer_id',
                'discount_id',
                'order_number',
                'payment_method',
                'currency',
                'subtotal',
                'discount_total',
                'shipping_fee',
                'tax_total',
                'total',
                'discount_code',
                'shipping_address',
                'customer_name',
                'customer_phone',
                'customer_email',
                'placed_at',
            ];

            if ($order->isDirty($immutable)) {
                throw new LogicException('Order pricing and customer snapshots are immutable.');
            }
        });
    }
}
