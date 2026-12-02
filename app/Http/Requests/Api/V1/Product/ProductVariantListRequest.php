<?php

namespace App\Http\Requests\Api\V1\Product;

use App\Http\Requests\Api\ApiListRequest;

class ProductVariantListRequest extends ApiListRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => ['sometimes', 'string', 'in:active,inactive'],
            'sort' => ['sometimes', 'string', 'in:sku,-sku,price,-price,available_quantity,-available_quantity,created_at,-created_at'],
        ]);
    }
}
