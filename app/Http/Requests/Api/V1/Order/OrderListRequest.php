<?php

namespace App\Http\Requests\Api\V1\Order;

use App\Enums\OrderStatus;
use App\Http\Requests\Api\ApiListRequest;
use Illuminate\Validation\Rule;

class OrderListRequest extends ApiListRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => ['sometimes', Rule::enum(OrderStatus::class)],
            'sort' => ['sometimes', 'string', 'in:placed_at,-placed_at,created_at,-created_at,order_number,-order_number,status,-status,total,-total'],
        ]);
    }
}
