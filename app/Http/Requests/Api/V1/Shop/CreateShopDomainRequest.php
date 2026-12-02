<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Http\Requests\Api\BaseApiRequest;

class CreateShopDomainRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->exists('type')) {
            $this->merge(['type' => 'custom']);
        }
    }

    public function rules(): array
    {
        return [
            'domain' => ['required', 'string', 'max:253'],
            'type' => ['required', 'in:custom'],
        ];
    }
}
