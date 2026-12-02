<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Http\Requests\Api\ApiListRequest;

class PlatformShopListRequest extends ApiListRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => ['sometimes', 'string', 'in:pending,active,suspended,inactive'],
            'sort' => ['sometimes', 'string', 'in:created_at,-created_at,name,-name,status,-status'],
        ]);
    }
}
