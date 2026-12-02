<?php

namespace App\Http\Resources\Api\V1\Customer;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class CustomerResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'customer_code' => $this->customer_code,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'status' => $this->status,
            'total_orders' => $this->total_orders,
            'total_spending' => $this->total_spending,
            'last_order_at' => $this->last_order_at?->toISOString(),
            'segment' => $this->segment,
            'user_id' => $this->when($request->is('api/v1/shop/*'), $this->customer?->user_id),
            'addresses' => $this->whenLoaded(
                'addresses',
                fn () => CustomerAddressResource::collection($this->addresses),
            ),
            'tags' => $this->whenLoaded(
                'tags',
                fn () => CustomerTagResource::collection($this->tags),
            ),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
