<?php

namespace App\Http\Requests\Api\V1\Order;

use App\Http\Requests\Api\BaseApiRequest;

class CancelOrderRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['reason' => ['sometimes', 'nullable', 'string', 'max:2000']];
    }
}
