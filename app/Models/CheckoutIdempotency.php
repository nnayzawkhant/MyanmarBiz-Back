<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckoutIdempotency extends Model
{
    protected $fillable = [
        'shop_id',
        'customer_id',
        'order_id',
        'key_hash',
        'request_hash',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
