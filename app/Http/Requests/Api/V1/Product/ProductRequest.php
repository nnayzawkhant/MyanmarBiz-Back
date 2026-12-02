<?php

namespace App\Http\Requests\Api\V1\Product;

use App\Http\Requests\Api\BaseApiRequest;
use App\Models\Product;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;

class ProductRequest extends BaseApiRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('sku') && is_string($this->input('sku'))) {
            $this->merge(['sku' => strtoupper(trim($this->input('sku')))]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = app(TenantContext::class)->currentShopId();
        $productId = $this->route('product');
        $product = $productId
            ? Product::query()->forShop($shopId)->findOrFail($productId)
            : null;

        return [
            'category_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('categories', 'id')
                    ->where('shop_id', $shopId)
                    ->whereNull('deleted_at'),
            ],
            'name' => [$product ? 'sometimes' : 'required', 'string', 'max:180'],
            'slug' => [
                'sometimes',
                'required',
                'string',
                'max:200',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('products', 'slug')->where('shop_id', $shopId)->ignore($product?->getKey()),
            ],
            'sku' => [
                $product ? 'sometimes' : 'required',
                'string',
                'max:100',
                Rule::unique('products', 'sku')->where('shop_id', $shopId)->ignore($product?->getKey()),
            ],
            'barcode' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
                Rule::unique('products', 'barcode')->where('shop_id', $shopId)->ignore($product?->getKey()),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'short_description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'cost_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'selling_price' => [$product ? 'sometimes' : 'required', 'numeric', 'min:0', 'decimal:0,2'],
            'compare_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'status' => ['sometimes', 'required', 'in:draft,active,archived'],
            'is_featured' => ['sometimes', 'boolean'],
            'track_inventory' => ['sometimes', 'boolean'],
            'allow_backorder' => ['sometimes', 'boolean'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'unit' => ['sometimes', 'required', 'string', 'max:40'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'image_file_ids' => ['sometimes', 'array', 'max:20'],
            'image_file_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('files', 'id')
                    ->where('shop_id', $shopId)
                    ->where('category', 'product_image')
                    ->where('visibility', 'public')
                    ->whereNull('deleted_at'),
            ],
        ];
    }
}
