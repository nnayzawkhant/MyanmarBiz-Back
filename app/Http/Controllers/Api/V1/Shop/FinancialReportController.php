<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Expense\ExpenseSummaryRequest;
use App\Http\Responses\ApiResponse;
use App\Services\Expense\ExpenseService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class FinancialReportController extends Controller
{
    public function __construct(
        private readonly ExpenseService $expenseService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function profit(ExpenseSummaryRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('reports.view', $shop);

        return ApiResponse::success(
            'Monthly profit summary retrieved successfully.',
            $this->expenseService->monthlyProfit($shop, $request->validated('month')),
        );
    }
}
