<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class OrderStatusHistory extends Model
{
    protected $fillable = [
        'shop_id',
        'order_id',
        'from_status',
        'to_status',
        'source',
        'note',
        'changed_by',
    ];

    protected function casts(): array
    {
        return [
            'from_status' => OrderStatus::class,
            'to_status' => OrderStatus::class,
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Order status history is immutable.');
        });

        static::deleting(function (): never {
            throw new LogicException('Order status history is immutable.');
        });
    }
}
