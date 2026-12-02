<?php

namespace App\Http\Requests\Api\V1\Review;

use App\Http\Requests\Api\BaseApiRequest;

class StoreProductReviewRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'shop_id' => ['prohibited'],
            'customer_id' => ['prohibited'],
            'shop_customer_id' => ['prohibited'],
            'product_id' => ['prohibited'],
            'order_id' => ['prohibited'],
            'status' => ['prohibited'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'content' => ['required', 'string', 'min:3', 'max:5000'],
        ];
    }
}
