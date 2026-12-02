<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ShopCustomer extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'shop_id',
        'customer_id',
        'customer_code',
        'name',
        'phone',
        'email',
        'address',
        'status',
        'total_orders',
        'total_spending',
        'last_order_at',
    ];

    protected function casts(): array
    {
        return [
            'total_orders' => 'integer',
            'total_spending' => 'decimal:2',
            'last_order_at' => 'datetime',
        ];
    }

    protected function getSegmentAttribute(): string
    {
        [$whole, $fraction] = array_pad(explode('.', (string) $this->total_spending, 2), 2, '0');
        $spendingCents = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        if ($spendingCents >= 10_000_000) {
            return 'vip';
        }
        if ($this->total_orders > 0
            && ($this->last_order_at === null || $this->last_order_at->lt(now()->subDays(90)))) {
            return 'at_risk';
        }
        if ($this->total_orders > 1) {
            return 'repeat';
        }

        return 'new';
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

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class)->orderByDesc('is_default')->orderBy('id');
    }

    public function tags(): HasMany
    {
        return $this->hasMany(CustomerTag::class)->orderBy('name');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(CustomerNote::class)->latest('id');
    }

    public function carts(): HasMany
    {
        return $this->hasMany(Cart::class);
    }
}
