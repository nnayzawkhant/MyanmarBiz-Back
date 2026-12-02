<?php

namespace App\Http\Requests\Api\V1\Product;

use App\Http\Requests\Api\ApiListRequest;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;

class ProductListRequest extends ApiListRequest
{
    public function rules(): array
    {
        $shopId = app(TenantContext::class)->currentShopId();

        return array_merge(parent::rules(), [
            'category_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->where('shop_id', $shopId)->whereNull('deleted_at'),
            ],
            'status' => ['sometimes', 'string', 'in:draft,active,archived'],
            'min_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'max_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2', 'gte:min_price'],
            'featured' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'string', 'in:name,-name,slug,-slug,sku,-sku,selling_price,-selling_price,created_at,-created_at'],
        ]);
    }
}
