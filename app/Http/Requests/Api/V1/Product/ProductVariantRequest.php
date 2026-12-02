<?php

namespace App\Http\Requests\Api\V1\Product;

use App\Http\Requests\Api\BaseApiRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ProductVariantRequest extends BaseApiRequest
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
        $product = Product::query()->forShop($shopId)->findOrFail($productId);
        $variantId = $this->route('variant');
        $variant = $variantId
            ? ProductVariant::query()
                ->where('shop_id', $shopId)
                ->where('product_id', $product->getKey())
                ->findOrFail($variantId)
            : null;

        return [
            'sku' => [
                $variant ? 'sometimes' : 'required',
                'string',
                'max:100',
                Rule::unique('product_variants', 'sku')
                    ->where('shop_id', $shopId)
                    ->ignore($variant?->getKey()),
            ],
            'barcode' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
                Rule::unique('product_variants', 'barcode')
                    ->where('shop_id', $shopId)
                    ->ignore($variant?->getKey()),
            ],
            'price' => [$variant ? 'sometimes' : 'required', 'numeric', 'min:0', 'decimal:0,2'],
            'cost_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'compare_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'track_inventory' => ['sometimes', 'boolean'],
            'allow_backorder' => ['sometimes', 'boolean'],
            'stock_quantity' => ['prohibited'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'attributes' => ['sometimes', 'nullable', 'array', 'max:20'],
            'status' => ['sometimes', 'required', 'in:active,inactive'],
            'options' => ['sometimes', 'array', 'max:10'],
            'options.*' => ['required', 'string', 'max:150'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $options = $this->input('options');
                if (! is_array($options)) {
                    return;
                }

                foreach ($options as $name => $value) {
                    if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 100) {
                        $validator->errors()->add('options', 'Option names must be non-empty strings up to 100 characters.');

                        break;
                    }

                    if (! is_string($value) || trim($value) === '') {
                        $validator->errors()->add("options.{$name}", 'Option values must be non-empty strings.');
                    }
                }
            },
        ];
    }
}
