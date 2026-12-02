<?php

namespace App\Http\Requests\Api\V1\Category;

use App\Http\Requests\Api\BaseApiRequest;
use App\Models\Category;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;

class CategoryRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = app(TenantContext::class)->currentShopId();
        $categoryId = $this->route('category');
        $category = $categoryId
            ? Category::query()->forShop($shopId)->findOrFail($categoryId)
            : null;

        return [
            'name' => [$category ? 'sometimes' : 'required', 'string', 'max:160'],
            'slug' => [
                'sometimes',
                'required',
                'string',
                'max:180',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('categories', 'slug')
                    ->where('shop_id', $shopId)
                    ->ignore($category?->getKey()),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'parent_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('categories', 'id')
                    ->where('shop_id', $shopId)
                    ->whereNull('deleted_at'),
            ],
            'image_file_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('files', 'id')
                    ->where('shop_id', $shopId)
                    ->where('category', 'category_image')
                    ->whereNull('deleted_at'),
            ],
            'status' => ['sometimes', 'required', 'in:active,inactive'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:4294967295'],
        ];
    }
}
