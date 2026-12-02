<?php

namespace App\Http\Requests\Api\V1\Wishlist;

use App\Http\Requests\Api\BaseApiRequest;

class AddWishlistItemRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'shop_id' => ['prohibited'],
            'customer_id' => ['prohibited'],
            'product_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
