<?php

namespace App\Http\Requests\Api\V1\Subscription;

use App\Http\Requests\Api\BaseApiRequest;

class SubscriptionPaymentRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reference' => ['nullable', 'string', 'max:150'],
        ];
    }
}
