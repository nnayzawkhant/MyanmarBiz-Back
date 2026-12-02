<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PosSale extends Model
{
    protected $fillable = [
        'shop_id',
        'pos_session_id',
        'cashier_id',
        'customer_id',
        'shop_customer_id',
        'receipt_number',
        'status',
        'idempotency_hash',
        'request_hash',
        'discount_code',
        'subtotal',
        'discount_total',
        'total',
        'currency',
        'customer_name',
        'customer_phone',
        'sold_at',
        'refunded_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'total' => 'decimal:2',
            'sold_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function scopeForShop(Builder $query, int $shopId): Builder
    {
        return $query->where('shop_id', $shopId);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'pos_session_id');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function shopCustomer(): BelongsTo
    {
        return $this->belongsTo(ShopCustomer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PosSaleItem::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PosPayment::class)->orderBy('id');
    }
}
