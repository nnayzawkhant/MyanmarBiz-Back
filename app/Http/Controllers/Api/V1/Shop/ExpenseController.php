<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Expense\ExpenseListRequest;
use App\Http\Requests\Api\V1\Expense\ExpenseRequest;
use App\Http\Requests\Api\V1\Expense\ExpenseSummaryRequest;
use App\Http\Resources\Api\V1\Expense\ExpenseCategoryResource;
use App\Http\Resources\Api\V1\Expense\ExpenseResource;
use App\Http\Responses\ApiResponse;
use App\Models\Expense;
use App\Services\Expense\ExpenseService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class ExpenseController extends Controller
{
    public function __construct(
        private readonly ExpenseService $expenseService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function categories(): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('expenses.manage', $shop);

        return ApiResponse::success('Expense categories retrieved successfully.', [
            'categories' => array_map(
                static fn ($category): array => ExpenseCategoryResource::make($category)->resolve(request()),
                $this->expenseService->categories($shop),
            ),
        ]);
    }

    public function index(ExpenseListRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('expenses.manage', $shop);
        $expenses = $this->expenseService->paginate($shop, $request->validated());

        return ApiResponse::paginated(
            'Expenses retrieved successfully.',
            $expenses,
            static fn (Expense $expense): array => ExpenseResource::make($expense)->resolve($request),
        );
    }

    public function store(ExpenseRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('expenses.manage', $shop);
        $expense = $this->expenseService->create($shop, $request->user(), $request->validated());

        return ApiResponse::success(
            'Expense created successfully.',
            ['expense' => ExpenseResource::make($expense)->resolve($request)],
            status: 201,
        );
    }

    public function show(int $expense): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('expenses.manage', $shop);
        $expense = $this->expenseService->find($shop, $expense);

        return ApiResponse::success('Expense retrieved successfully.', [
            'expense' => ExpenseResource::make($expense)->resolve(request()),
        ]);
    }

    public function update(ExpenseRequest $request, int $expense): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('expenses.manage', $shop);
        $expense = $this->expenseService->find($shop, $expense);
        $expense = $this->expenseService->update($shop, $expense, $request->user(), $request->validated());

        return ApiResponse::success('Expense updated successfully.', [
            'expense' => ExpenseResource::make($expense)->resolve($request),
        ]);
    }

    public function destroy(int $expense): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('expenses.manage', $shop);
        $expense = $this->expenseService->find($shop, $expense);
        $this->expenseService->delete($shop, $expense, request()->user());

        return ApiResponse::success('Expense deleted successfully.');
    }

    public function summary(ExpenseSummaryRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('expenses.manage', $shop);

        return ApiResponse::success(
            'Monthly expense summary retrieved successfully.',
            $this->expenseService->monthlySummary($shop, $request->validated('month')),
        );
    }
}
