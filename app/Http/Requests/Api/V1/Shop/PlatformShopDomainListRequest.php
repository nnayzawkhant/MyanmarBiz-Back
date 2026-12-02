<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Http\Requests\Api\ApiListRequest;

class PlatformShopDomainListRequest extends ApiListRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => [
                'sometimes',
                'string',
                'in:pending,verification_required,verified,active,rejected,suspended',
            ],
            'sort' => ['sometimes', 'string', 'in:created_at,-created_at,domain,-domain,status,-status'],
        ]);
    }
}
