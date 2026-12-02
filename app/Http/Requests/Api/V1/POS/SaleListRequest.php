<?php

namespace App\Http\Requests\Api\V1\POS;

use App\Http\Requests\Api\ApiListRequest;
use Illuminate\Validation\Rule;

class SaleListRequest extends ApiListRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => ['sometimes', Rule::in(['completed', 'refunded'])],
            'sort' => ['sometimes', 'string', 'in:sold_at,-sold_at,total,-total,receipt_number,-receipt_number'],
        ]);
    }
}
