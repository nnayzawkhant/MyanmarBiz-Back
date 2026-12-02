<?php

namespace App\Http\Requests\Api\V1\ProductBundle;

use App\Http\Requests\Api\ApiListRequest;
use Illuminate\Validation\Rule;

class ProductBundleListRequest extends ApiListRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => ['sometimes', Rule::in(['draft', 'active', 'archived'])],
            'featured' => ['sometimes', 'boolean'],
        ]);
    }
}
