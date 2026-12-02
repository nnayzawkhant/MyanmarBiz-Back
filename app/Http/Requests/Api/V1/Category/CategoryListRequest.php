<?php

namespace App\Http\Requests\Api\V1\Category;

use App\Http\Requests\Api\ApiListRequest;

class CategoryListRequest extends ApiListRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => ['sometimes', 'string', 'in:active,inactive'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'sort' => ['sometimes', 'string', 'in:name,-name,slug,-slug,sort_order,-sort_order,status,-status,created_at,-created_at'],
        ]);
    }
}
