<?php

namespace App\Http\Requests\Api\V1\POS;

use App\Http\Requests\Api\BaseApiRequest;

class RefundSaleRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'shop_id' => ['prohibited'],
            'amount' => ['prohibited'],
            'refund_amount' => ['prohibited'],
        ];
    }
}
