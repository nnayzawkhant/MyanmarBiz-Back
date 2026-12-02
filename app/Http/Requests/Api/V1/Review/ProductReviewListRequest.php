<?php

namespace App\Http\Requests\Api\V1\Review;

use App\Http\Requests\Api\BaseApiRequest;

class ProductReviewListRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }
}
