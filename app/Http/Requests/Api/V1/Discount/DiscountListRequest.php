<?php

namespace App\Http\Requests\Api\V1\Discount;

use App\Http\Requests\Api\ApiListRequest;
use Illuminate\Validation\Rule;

class DiscountListRequest extends ApiListRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ]);
    }
}
