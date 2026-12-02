<?php

namespace App\Http\Resources\Api\V1\Checkout;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class OrderItemResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'variant_id' => $this->product_variant_id,
            'product_name' => $this->product_name,
            'sku' => $this->sku,
            'variant_options' => $this->variant_options ?? (object) [],
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'discount' => $this->discount,
            'subtotal' => $this->subtotal,
        ];
    }
}
