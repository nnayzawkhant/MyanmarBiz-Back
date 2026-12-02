<?php

namespace App\Http\Requests\Api\V1\Inventory;

use App\Http\Requests\Api\ApiListRequest;

class InventoryTransactionListRequest extends ApiListRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'type' => ['sometimes', 'string', 'in:purchase,sale,return,adjustment,damage,transfer,opening_stock,reservation,reservation_release'],
            'product_id' => ['sometimes', 'integer'],
            'reference_type' => ['sometimes', 'string', 'max:100'],
            'reference_id' => ['sometimes', 'integer', 'min:1'],
            'sort' => ['sometimes', 'string', 'in:created_at,-created_at,type,-type,quantity_change,-quantity_change,id,-id'],
        ]);
    }
}
