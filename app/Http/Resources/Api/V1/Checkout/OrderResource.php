<?php

namespace App\Http\Resources\Api\V1\Checkout;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class OrderResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status->value,
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            'currency' => $this->currency,
            'shipping_address' => $this->shipping_address,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'customer_email' => $this->customer_email,
            'customer_note' => $this->customer_note,
            'placed_at' => $this->placed_at?->toISOString(),
        ];
    }
}
