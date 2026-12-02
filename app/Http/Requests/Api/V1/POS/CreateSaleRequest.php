<?php

namespace App\Http\Requests\Api\V1\POS;

use App\Http\Requests\Api\BaseApiRequest;
use Illuminate\Validation\Rule;

class CreateSaleRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['required', 'array:product_id,variant_id,quantity'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.variant_id' => ['nullable', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3', 'max:999999999999.999'],
            'payment_method' => ['required', Rule::in(['cash', 'kbzpay', 'wavepay', 'bank', 'other'])],
            'payment_reference' => ['nullable', 'string', 'max:150'],
            'amount_received' => ['nullable', 'numeric', 'gte:0', 'decimal:0,2', 'max:9999999999999.99'],
            'discount_code' => ['nullable', 'string', 'max:64'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'customer_name' => ['nullable', 'string', 'max:180'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
            'shop_id' => ['prohibited'],
            'price' => ['prohibited'],
            'unit_price' => ['prohibited'],
            'subtotal' => ['prohibited'],
            'discount' => ['prohibited'],
            'discount_total' => ['prohibited'],
            'total' => ['prohibited'],
            'grand_total' => ['prohibited'],
            'discount_amount' => ['prohibited'],
            'payments' => ['prohibited'],
            'change_amount' => ['prohibited'],
            'cashier_id' => ['prohibited'],
            'pos_session_id' => ['prohibited'],
            'receipt_number' => ['prohibited'],
            'idempotency_hash' => ['prohibited'],
            'payment_status' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}
