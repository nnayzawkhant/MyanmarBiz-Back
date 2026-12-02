<?php

namespace App\Http\Requests\Api\V1\Customer;

use App\Http\Requests\Api\BaseApiRequest;

class CustomerNoteRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'shop_id' => ['prohibited'],
            'note' => ['required', 'string', 'max:10000'],
        ];
    }
}
