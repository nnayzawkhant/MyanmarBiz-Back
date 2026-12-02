<?php

namespace App\Http\Resources\Api\V1\Wishlist;

use App\Http\Resources\Api\V1\BaseApiResource;
use App\Http\Resources\Api\V1\Product\ProductResource;
use Illuminate\Http\Request;

class WishlistItemResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product' => $this->whenLoaded(
                'product',
                fn (): ?array => $this->product
                    ? ProductResource::make($this->product)->resolve($request)
                    : null,
            ),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
