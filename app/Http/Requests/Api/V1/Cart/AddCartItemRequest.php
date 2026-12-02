<?php

namespace App\Http\Requests\Api\V1\Cart;

use App\Http\Requests\Api\BaseApiRequest;

class AddCartItemRequest extends BaseApiRequest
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
            'price' => ['prohibited'],
            'unit_price' => ['prohibited'],
            'subtotal' => ['prohibited'],
            'discount' => ['prohibited'],
            'discount_amount' => ['prohibited'],
            'total' => ['prohibited'],
            'cart_total' => ['prohibited'],
            'product_id' => ['required', 'integer', 'min:1'],
            'variant_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'quantity' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999999.999'],
        ];
    }
}
