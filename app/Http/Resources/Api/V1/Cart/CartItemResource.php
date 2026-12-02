<?php

namespace App\Http\Resources\Api\V1\Cart;

use App\Http\Resources\Api\V1\BaseApiResource;
use App\Support\CartMoney;
use Illuminate\Http\Request;

class CartItemResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'variant_id' => $this->product_variant_id,
            'product' => $this->whenLoaded('product', fn (): ?array => $this->product ? [
                'id' => $this->product->id,
                'name' => $this->product->name,
                'slug' => $this->product->slug,
                'short_description' => $this->product->short_description,
            ] : null),
            'variant' => $this->whenLoaded('variant', fn (): ?array => $this->variant ? [
                'id' => $this->variant->id,
                'options' => $this->variant->optionValues->mapWithKeys(
                    fn ($value): array => [$value->option->name => $value->value],
                ),
            ] : null),
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'subtotal' => CartMoney::lineTotal((string) $this->unit_price, (string) $this->quantity),
        ];
    }
}
