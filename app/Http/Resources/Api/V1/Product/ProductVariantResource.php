<?php

namespace App\Http\Resources\Api\V1\Product;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class ProductVariantResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        $shopRequest = $request->is('api/v1/shop/*');
        $purchasable = $this->status === 'active'
            && (! $this->track_inventory || $this->available_quantity > 0 || $this->allow_backorder);

        return [
            'id' => $this->id,
            'sku' => $this->when($shopRequest, $this->sku),
            'barcode' => $this->when($shopRequest, $this->barcode),
            'price' => $this->price,
            'cost_price' => $this->when($shopRequest, $this->cost_price),
            'compare_price' => $this->compare_price,
            'track_inventory' => $this->when($shopRequest, $this->track_inventory),
            'allow_backorder' => $this->when($shopRequest, $this->allow_backorder),
            'stock_quantity' => $this->when($shopRequest, $this->stock_quantity),
            'reserved_quantity' => $this->when($shopRequest, $this->reserved_quantity),
            'available_quantity' => $this->when($shopRequest, $this->available_quantity),
            'stock_status' => $this->when($shopRequest, $this->stock_status),
            'available' => $this->when($shopRequest, $purchasable),
            'weight' => $this->weight,
            'status' => $this->when($shopRequest, $this->status),
            'attributes' => $this->attributes,
            'options' => $this->whenLoaded(
                'optionValues',
                fn () => $this->optionValues->mapWithKeys(
                    fn ($value): array => [$value->option->name => $value->value],
                ),
            ),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
