<?php

namespace App\Models;

use App\Enums\ShopMemberStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopMember extends Model
{
    protected $fillable = ['shop_id', 'user_id', 'status', 'joined_at'];

    protected function casts(): array
    {
        return [
            'status' => ShopMemberStatus::class,
            'joined_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
