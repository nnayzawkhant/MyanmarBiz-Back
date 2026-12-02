<?php

namespace App\Http\Resources\Api\V1\Product;

use App\Http\Resources\Api\V1\BaseApiResource;
use App\Http\Resources\Api\V1\Category\CategoryResource;
use App\Http\Resources\Api\V1\File\StoredFileResource;
use Illuminate\Http\Request;

class ProductResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        $shopRequest = $request->is('api/v1/shop/*');
        $storefront = ! $shopRequest;
        $inventory = $shopRequest && $this->track_inventory ? $this->inventory : null;
        $variants = $this->resource->relationLoaded('variants')
            ? $this->resource->getRelation('variants')
            : collect();
        $purchasablePrice = $variants->isNotEmpty()
            ? $variants->min('price')
            : $this->selling_price;

        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'sku' => $this->when($shopRequest, $this->sku),
            'barcode' => $this->when($shopRequest, $this->barcode),
            'description' => $this->description,
            'short_description' => $this->short_description,
            'cost_price' => $this->when(
                $shopRequest,
                $this->cost_price,
            ),
            'selling_price' => $storefront ? $purchasablePrice : $this->selling_price,
            'purchasable_price' => $this->when($storefront, $purchasablePrice),
            'compare_price' => $this->compare_price,
            'status' => $this->status,
            'is_available' => $this->when(
                $this->resource->offsetExists('wishlist_available'),
                (bool) $this->wishlist_available,
            ),
            'is_featured' => $this->is_featured,
            'track_inventory' => $this->when($shopRequest, $this->track_inventory),
            'allow_backorder' => $this->when($shopRequest, $this->allow_backorder),
            'stock_quantity' => $this->when(
                $shopRequest && $this->track_inventory,
                $inventory?->quantity ?? '0.000',
            ),
            'reserved_quantity' => $this->when(
                $shopRequest && $this->track_inventory,
                $inventory?->reserved_quantity ?? '0.000',
            ),
            'available_quantity' => $this->when(
                $shopRequest && $this->track_inventory,
                $inventory?->available_quantity ?? '0.000',
            ),
            'weight' => $this->weight,
            'unit' => $this->unit,
            'metadata' => $this->when($shopRequest, $this->metadata),
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'images' => $this->whenLoaded(
                'images',
                fn () => $this->images->map(
                    static fn ($image) => StoredFileResource::make($image)->resolve($request),
                )->values(),
            ),
            'variants' => $this->when(
                $storefront && $this->resource->relationLoaded('variants'),
                fn () => ProductVariantResource::collection($this->resource->getRelation('variants')),
            ),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
