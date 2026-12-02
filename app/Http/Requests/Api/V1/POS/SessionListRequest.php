<?php

namespace App\Http\Requests\Api\V1\POS;

use App\Http\Requests\Api\BaseApiRequest;
use Illuminate\Validation\Rule;

class SessionListRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status' => ['sometimes', Rule::in(['open', 'closed'])],
        ];
    }
}
