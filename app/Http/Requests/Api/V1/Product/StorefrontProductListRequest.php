<?php

namespace App\Http\Requests\Api\V1\Product;

use App\Http\Requests\Api\ApiListRequest;
use Illuminate\Validation\Rule;

class StorefrontProductListRequest extends ApiListRequest
{
    public function rules(): array
    {
        $resolution = $this->attributes->get('domain_resolution');
        $shopId = $resolution['shop']?->getKey();

        return array_merge(parent::rules(), [
            'category_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('categories', 'id')
                    ->where('shop_id', $shopId ?? 0)
                    ->where('status', 'active')
                    ->whereNull('deleted_at'),
            ],
            'min_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'max_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2', 'gte:min_price'],
            'featured' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'string', 'in:name,-name,selling_price,-selling_price,created_at,-created_at'],
        ]);
    }
}
