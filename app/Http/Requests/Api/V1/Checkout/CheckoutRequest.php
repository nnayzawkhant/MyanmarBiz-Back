<?php

namespace App\Http\Requests\Api\V1\Checkout;

use App\Http\Requests\Api\BaseApiRequest;

class CheckoutRequest extends BaseApiRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'customer_address_id' => ['required', 'integer', 'min:1'],
            'payment_method' => ['required', 'string', 'max:40', 'regex:/\A[a-z0-9_-]+\z/'],
            'discount_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'customer_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'shop_id' => ['prohibited'],
            'customer_id' => ['prohibited'],
            'cart_id' => ['prohibited'],
            'price' => ['prohibited'],
            'unit_price' => ['prohibited'],
            'subtotal' => ['prohibited'],
            'discount' => ['prohibited'],
            'discount_total' => ['prohibited'],
            'shipping_fee' => ['prohibited'],
            'tax' => ['prohibited'],
            'tax_total' => ['prohibited'],
            'total' => ['prohibited'],
            'grand_total' => ['prohibited'],
            'payment_status' => ['prohibited'],
            'paid' => ['prohibited'],
        ];
    }
}
