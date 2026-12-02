<?php

namespace App\Http\Resources\Api\V1\Review;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class ProductReviewResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_name' => $this->shopCustomer?->name ?? 'Customer',
            'rating' => $this->rating,
            'content' => $this->content,
            'status' => $this->status,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
