<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Http\Requests\Api\BaseApiRequest;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateShopRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = $this->is('api/v1/platform/shops/*')
            ? $this->route('shop')?->getKey()
            : app(TenantContext::class)->currentShopId();
        $rules = [
            'name' => ['sometimes', 'required', 'string', 'max:180'],
            'logo_file_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('files', 'id')
                    ->where('shop_id', $shopId)
                    ->where('category', 'shop_logo')
                    ->where('visibility', 'public'),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:254'],
            'address' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'township' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'string', 'max:100'],
            'country' => ['sometimes', 'required', 'string', 'max:100'],
            'timezone' => ['sometimes', 'required', 'timezone'],
            'currency' => ['sometimes', 'required', 'string', 'size:3', 'alpha'],
        ];

        if ($this->is('api/v1/platform/shops/*')) {
            $rules['status'] = ['sometimes', 'required', Rule::in(['pending', 'active', 'suspended', 'inactive'])];
        } else {
            $rules['status'] = ['prohibited'];
        }

        return $rules;
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! array_intersect(array_keys($this->rules()), array_keys($this->all()))) {
                    $validator->errors()->add('shop', 'At least one shop field must be provided.');
                }
            },
        ];
    }
}
