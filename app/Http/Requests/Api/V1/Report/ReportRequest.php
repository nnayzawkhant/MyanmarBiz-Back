<?php

namespace App\Http\Requests\Api\V1\Report;

use App\Http\Requests\Api\ApiListRequest;
use Illuminate\Validation\Rule;

class ReportRequest extends ApiListRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'period' => ['sometimes', Rule::in(['today', 'yesterday', 'this_week', 'this_month', 'last_month', 'custom'])],
            'from_date' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to_date' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'month' => ['sometimes', 'date_format:Y-m'],
            'status' => ['sometimes', 'string', 'max:30'],
            'payment_method' => ['sometimes', 'string', 'max:40'],
            'category_id' => ['sometimes', 'integer', 'min:1'],
            'cashier_id' => ['sometimes', 'integer', 'min:1'],
            'stock_status' => ['sometimes', Rule::in(['in_stock', 'low_stock', 'out_of_stock'])],
            'report' => ['sometimes', Rule::in([
                'sales',
                'pos_sales',
                'pos-sales',
                'online_sales',
                'online-sales',
                'expenses',
                'profit_loss',
                'profit-loss',
                'products',
                'categories',
                'inventory',
                'customers',
                'payments',
                'daily_sales',
                'daily-sales',
                'monthly_sales',
                'monthly-sales',
                'cashier_performance',
                'cashier-performance',
            ])],
            'format' => ['sometimes', Rule::in(['csv', 'xlsx', 'pdf'])],
            'shop_id' => ['prohibited'],
        ]);
    }
}
