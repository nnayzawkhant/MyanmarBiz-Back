<?php

namespace App\Http\Requests\Api\V1\Expense;

use App\Http\Requests\Api\ApiListRequest;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;

class ExpenseListRequest extends ApiListRequest
{
    public function rules(): array
    {
        $shopId = app(TenantContext::class)->currentShopId();

        return array_merge(parent::rules(), [
            'category_id' => [
                'sometimes',
                'integer',
                Rule::exists('expense_categories', 'id')->where('shop_id', $shopId),
            ],
            'month' => ['sometimes', 'date_format:Y-m'],
            'from_date' => ['sometimes', 'date_format:Y-m-d'],
            'to_date' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'sort' => ['sometimes', 'string', 'in:expense_date,-expense_date,title,-title,amount,-amount,created_at,-created_at'],
        ]);
    }
}
