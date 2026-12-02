<?php

namespace App\Http\Requests\Api\V1\Expense;

use App\Enums\FileCategory;
use App\Enums\FileVisibility;
use App\Http\Requests\Api\BaseApiRequest;
use App\Models\Expense;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;

class ExpenseRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = app(TenantContext::class)->currentShopId();
        $expenseId = $this->route('expense');
        $isUpdate = $expenseId !== null;
        if ($isUpdate) {
            Expense::query()->forShop($shopId)->findOrFail($expenseId);
        }

        return [
            'category_id' => [
                $isUpdate ? 'sometimes' : 'required',
                'integer',
                Rule::exists('expense_categories', 'id')->where('shop_id', $shopId),
            ],
            'title' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:180'],
            'amount' => [$isUpdate ? 'sometimes' : 'required', 'numeric', 'gt:0', 'decimal:0,2', 'max:9999999999999.99'],
            'expense_date' => [$isUpdate ? 'sometimes' : 'required', 'date_format:Y-m-d'],
            'payment_method' => [
                $isUpdate ? 'sometimes' : 'required',
                Rule::in(['cash', 'bank_transfer', 'kbzpay', 'wavepay', 'aya_pay', 'other']),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'attachment_file_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('files', 'id')
                    ->where('shop_id', $shopId)
                    ->where('category', FileCategory::ExpenseDocument->value)
                    ->where('visibility', FileVisibility::Private->value)
                    ->whereNull('deleted_at'),
            ],
            'shop_id' => ['prohibited'],
            'created_by' => ['prohibited'],
            'id' => ['prohibited'],
            'deleted_at' => ['prohibited'],
        ];
    }
}
