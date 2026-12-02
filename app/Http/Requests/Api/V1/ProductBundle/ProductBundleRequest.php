<?php

namespace App\Http\Requests\Api\V1\ProductBundle;

use App\Http\Requests\Api\BaseApiRequest;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;

class ProductBundleRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = app(TenantContext::class)->currentShopId();
        $isUpdate = $this->route('bundle') !== null;
        $required = $isUpdate ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:180'],
            'slug' => ['sometimes', 'string', 'max:190', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sku' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => [$required, Rule::in(['draft', 'active', 'archived'])],
            'pricing_mode' => [$required, Rule::in(['fixed', 'percentage'])],
            'selling_price' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'decimal:0,2'],
            'discount_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:starts_at'],
            'featured' => ['sometimes', 'boolean'],
            'image_file_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('files', 'id')
                    ->where('shop_id', $shopId)
                    ->where('category', 'product_image')
                    ->where('visibility', 'public')
                    ->whereNull('deleted_at'),
            ],
            'items' => [$required, 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.product_variant_id' => ['sometimes', 'nullable', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3', 'max:999999999999.999'],
        ];
    }
}
