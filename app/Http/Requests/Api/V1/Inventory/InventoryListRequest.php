<?php

namespace App\Http\Requests\Api\V1\Inventory;

use App\Http\Requests\Api\ApiListRequest;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;

class InventoryListRequest extends ApiListRequest
{
    public function rules(): array
    {
        $shopId = app(TenantContext::class)->currentShopId();

        return array_merge(parent::rules(), [
            'product_id' => ['sometimes', 'integer', Rule::exists('products', 'id')->where('shop_id', $shopId)],
            'stock_status' => ['sometimes', 'in:in_stock,low_stock,out_of_stock'],
            'sort' => ['sometimes', 'string', 'in:product_id,-product_id,quantity,-quantity,reserved_quantity,-reserved_quantity,reorder_level,-reorder_level,created_at,-created_at'],
        ]);
    }
}
