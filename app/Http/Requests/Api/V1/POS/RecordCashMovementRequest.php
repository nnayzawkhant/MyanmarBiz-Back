<?php

namespace App\Http\Requests\Api\V1\POS;

use App\Http\Requests\Api\BaseApiRequest;
use Illuminate\Validation\Rule;

class RecordCashMovementRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'direction' => ['required', Rule::in(['cash_in', 'cash_out'])],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:9999999999999.99'],
            'reason' => ['required', 'string', 'max:500'],
            'shop_id' => ['prohibited'],
            'pos_session_id' => ['prohibited'],
            'recorded_by' => ['prohibited'],
            'idempotency_hash' => ['prohibited'],
            'request_hash' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'direction.in' => 'The cash movement must be cash in or cash out.',
            'amount.gt' => 'The cash movement amount must be greater than zero.',
            'reason.required' => 'A reason is required for every cash movement.',
        ];
    }
}
