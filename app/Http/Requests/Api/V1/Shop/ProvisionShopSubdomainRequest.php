<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Http\Requests\Api\BaseApiRequest;

class ProvisionShopSubdomainRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/'],
            'is_primary' => ['sometimes', 'boolean'],
        ];
    }
}
