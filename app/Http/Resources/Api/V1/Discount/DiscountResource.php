<?php

namespace App\Http\Resources\Api\V1\Discount;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class DiscountResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'type' => $this->type,
            'value' => $this->value,
            'minimum_order_amount' => $this->minimum_order_amount ?? $this->minimum_subtotal,
            'maximum_discount_amount' => $this->maximum_discount_amount ?? $this->maximum_discount,
            'start_at' => ($this->start_at ?? $this->starts_at)?->toISOString(),
            'end_at' => ($this->end_at ?? $this->ends_at)?->toISOString(),
            'usage_limit' => $this->usage_limit,
            'usage_count' => $this->usage_count,
            'customer_limit' => $this->customer_limit ?? $this->per_customer_limit,
            'status' => $this->status,
            'product_ids' => $this->whenLoaded('products', fn (): array => $this->products->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            'category_ids' => $this->whenLoaded('categories', fn (): array => $this->categories->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            'customer_ids' => $this->whenLoaded('customers', fn (): array => $this->customers->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
