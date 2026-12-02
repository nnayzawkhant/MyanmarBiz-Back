<?php

namespace App\Http\Requests\Api\V1\Customer;

use App\Http\Requests\Api\BaseApiRequest;

class CustomerTagRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'shop_id' => ['prohibited'],
            'name' => ['required', 'string', 'max:60'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ];
    }
}
