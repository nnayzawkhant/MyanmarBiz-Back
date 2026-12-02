<?php

namespace App\Http\Requests\Api\V1\Inventory;

use App\Http\Requests\Api\BaseApiRequest;
use App\Models\ProductVariant;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class InventoryAdjustmentRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = app(TenantContext::class)->currentShopId();

        return [
            'shop_id' => ['prohibited'],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('shop_id', $shopId)],
            'product_variant_id' => ['sometimes', 'nullable', 'integer'],
            'type' => ['required', 'string', 'in:purchase,sale,return,adjustment,damage,transfer,opening_stock'],
            'quantity_change' => ['required', 'numeric', 'decimal:0,3', 'min:-999999999999.999', 'max:999999999999.999', 'not_in:0,0.0,0.00,0.000'],
            'reorder_level' => ['sometimes', 'numeric', 'decimal:0,3', 'min:0', 'max:999999999999.999'],
            'reason' => ['required', 'string', 'max:500'],
            'reference_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'reference_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $variantId = $this->input('product_variant_id');
                $productId = $this->input('product_id');
                if ($variantId === null || $productId === null || ! is_numeric($productId)) {
                    return;
                }

                $variantExists = ProductVariant::query()
                    ->where('shop_id', app(TenantContext::class)->currentShopId())
                    ->where('product_id', $productId)
                    ->whereKey($variantId)
                    ->exists();
                if (! $variantExists) {
                    $validator->errors()->add('product_variant_id', 'The selected variant does not belong to this shop product.');
                }
            },
        ];
    }
}
