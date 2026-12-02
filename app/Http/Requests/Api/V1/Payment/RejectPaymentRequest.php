<?php

namespace App\Http\Requests\Api\V1\Payment;

use App\Http\Requests\Api\BaseApiRequest;

class RejectPaymentRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:2000']];
    }
}
