<?php

namespace App\Http\Requests\Api\V1\POS;

use App\Http\Requests\Api\BaseApiRequest;

class CloseSessionRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'actual_cash' => ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:9999999999999.99'],
            'shop_id' => ['prohibited'],
            'opening_cash' => ['prohibited'],
            'cash_sales' => ['prohibited'],
            'other_payments' => ['prohibited'],
            'refunds' => ['prohibited'],
            'expected_cash' => ['prohibited'],
            'difference' => ['prohibited'],
        ];
    }
}
