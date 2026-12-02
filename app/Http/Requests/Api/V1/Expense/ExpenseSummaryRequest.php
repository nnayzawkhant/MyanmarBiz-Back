<?php

namespace App\Http\Requests\Api\V1\Expense;

use App\Http\Requests\Api\BaseApiRequest;

class ExpenseSummaryRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['month' => ['sometimes', 'date_format:Y-m']];
    }
}
