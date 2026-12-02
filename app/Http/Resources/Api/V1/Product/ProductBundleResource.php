<?php

namespace App\Http\Resources\Api\V1\Product;

use App\Http\Resources\Api\V1\BaseApiResource;
use App\Http\Resources\Api\V1\File\StoredFileResource;
use Illuminate\Http\Request;

class ProductBundleResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        $items = $this->resource->relationLoaded('items')
            ? $this->items->map(fn ($item): array => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'product_name' => $item->product?->name,
                'sku' => $item->variant?->sku ?? $item->product?->sku,
                'quantity' => $item->quantity,
            ])->values()->all()
            : [];

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'sku' => $this->sku,
            'status' => $this->status,
            'pricing_mode' => $this->pricing_mode,
            'selling_price' => $this->selling_price,
            'discount_value' => $this->discount_value,
            'starts_at' => $this->starts_at?->toISOString(),
            'ends_at' => $this->ends_at?->toISOString(),
            'featured' => $this->featured,
            'image' => $this->resource->relationLoaded('image')
                ? ($this->image ? StoredFileResource::make($this->image)->resolve($request) : null)
                : null,
            'items' => $items,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
