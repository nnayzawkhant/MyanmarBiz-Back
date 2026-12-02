<?php

namespace App\Models;

use App\Enums\ShopDomainStatus;
use App\Enums\ShopDomainType;
use Database\Factories\ShopDomainFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopDomain extends Model
{
    /** @use HasFactory<ShopDomainFactory> */
    use HasFactory;

    protected $fillable = [
        'shop_id',
        'domain',
        'type',
        'is_primary',
        'status',
        'verification_token',
        'verified_at',
        'activated_at',
    ];

    protected $hidden = ['verification_token'];

    protected function casts(): array
    {
        return [
            'type' => ShopDomainType::class,
            'status' => ShopDomainStatus::class,
            'is_primary' => 'boolean',
            'verified_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
