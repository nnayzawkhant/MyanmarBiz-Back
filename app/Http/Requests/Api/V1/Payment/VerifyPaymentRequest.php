<?php

namespace App\Http\Requests\Api\V1\Payment;

use App\Http\Requests\Api\BaseApiRequest;

class VerifyPaymentRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['note' => ['nullable', 'string', 'max:2000']];
    }
}
