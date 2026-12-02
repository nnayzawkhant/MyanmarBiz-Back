<?php

namespace App\Http\Resources\Api\V1\Order;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class OrderItemSnapshotResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'variant_id' => $this->product_variant_id,
            'product_name' => $this->product_name,
            'sku' => $this->sku,
            'variant' => $this->variant_options ?? (object) [],
            'unit_price' => $this->unit_price,
            'quantity' => $this->quantity,
            'discount' => $this->discount,
            'subtotal' => $this->subtotal,
        ];
    }
}
