<?php

namespace App\Models;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StoredFile extends Model
{
    use SoftDeletes;

    protected $table = 'files';

    protected $fillable = [
        'uuid',
        'shop_id',
        'uploaded_by',
        'disk',
        'path',
        'original_name',
        'filename',
        'mime_type',
        'extension',
        'size',
        'visibility',
        'category',
        'metadata',
    ];

    protected $hidden = ['path', 'metadata'];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'visibility' => FileVisibility::class,
            'category' => FileCategory::class,
            'metadata' => 'array',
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

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function logoShops(): HasMany
    {
        return $this->hasMany(Shop::class, 'logo_file_id');
    }
}
