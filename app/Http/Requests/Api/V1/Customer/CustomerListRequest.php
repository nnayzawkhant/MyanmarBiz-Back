<?php

namespace App\Http\Requests\Api\V1\Customer;

use App\Http\Requests\Api\ApiListRequest;

class CustomerListRequest extends ApiListRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'phone' => ['sometimes', 'string', 'max:32'],
            'status' => ['sometimes', 'in:active,inactive'],
            'segment' => ['sometimes', 'in:new,repeat,vip,at_risk'],
            'tag' => ['sometimes', 'string', 'max:60'],
            'sort' => ['sometimes', 'string', 'in:name,-name,customer_code,-customer_code,total_orders,-total_orders,total_spending,-total_spending,last_order_at,-last_order_at,created_at,-created_at'],
        ]);
    }
}
