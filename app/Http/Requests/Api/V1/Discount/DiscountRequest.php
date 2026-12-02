<?php

namespace App\Http\Requests\Api\V1\Discount;

use App\Http\Requests\Api\BaseApiRequest;
use App\Models\Discount;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;

class DiscountRequest extends BaseApiRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('code') && is_string($this->input('code'))) {
            $this->merge(['code' => mb_strtoupper(trim($this->input('code')))]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = app(TenantContext::class)->currentShopId();
        $discountId = $this->route('discount');
        $discount = $discountId
            ? Discount::query()->where('shop_id', $shopId)->findOrFail($discountId)
            : null;

        return [
            'name' => [$discount ? 'sometimes' : 'required', 'string', 'max:160'],
            'code' => [
                $discount ? 'sometimes' : 'required',
                'string',
                'max:64',
                'regex:/\A[A-Z0-9][A-Z0-9_-]*\z/',
                Rule::unique('discounts', 'code')
                    ->where('shop_id', $shopId)
                    ->ignore($discount?->getKey()),
            ],
            'type' => [$discount ? 'sometimes' : 'required', Rule::in(['percentage', 'fixed'])],
            'value' => [$discount ? 'sometimes' : 'required', 'numeric', 'gt:0', 'decimal:0,2', 'max:9999999999999.99'],
            'minimum_order_amount' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2', 'max:9999999999999.99'],
            'maximum_discount_amount' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'decimal:0,2', 'max:9999999999999.99'],
            'start_at' => ['sometimes', 'nullable', 'date'],
            'end_at' => ['sometimes', 'nullable', 'date'],
            'usage_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:4294967295'],
            'customer_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:4294967295'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'product_ids' => ['sometimes', 'array', 'max:100'],
            'product_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('products', 'id')->where('shop_id', $shopId)->whereNull('deleted_at'),
            ],
            'category_ids' => ['sometimes', 'array', 'max:100'],
            'category_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('categories', 'id')->where('shop_id', $shopId)->whereNull('deleted_at'),
            ],
            'customer_ids' => ['sometimes', 'array', 'max:100'],
            'customer_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('shop_customers', 'customer_id')
                    ->where('shop_id', $shopId)
                    ->where('status', 'active')
                    ->whereNull('deleted_at'),
            ],
            'shop_id' => ['prohibited'],
            'usage_count' => ['prohibited'],
            'minimum_subtotal' => ['prohibited'],
            'maximum_discount' => ['prohibited'],
            'starts_at' => ['prohibited'],
            'ends_at' => ['prohibited'],
            'per_customer_limit' => ['prohibited'],
        ];
    }
}
