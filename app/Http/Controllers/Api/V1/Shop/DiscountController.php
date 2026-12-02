<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Discount\DiscountListRequest;
use App\Http\Requests\Api\V1\Discount\DiscountRequest;
use App\Http\Resources\Api\V1\Discount\DiscountResource;
use App\Http\Responses\ApiResponse;
use App\Models\Discount;
use App\Services\Discount\DiscountService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class DiscountController extends Controller
{
    public function __construct(
        private readonly DiscountService $discountService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(DiscountListRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('discount.manage', $shop);
        $discounts = $this->discountService->paginate($shop, $request->validated());

        return ApiResponse::paginated(
            'Discounts retrieved successfully.',
            $discounts,
            static fn (Discount $discount): array => DiscountResource::make($discount)->resolve($request),
        );
    }

    public function store(DiscountRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('discount.manage', $shop);
        $discount = $this->discountService->create($shop, $request->user(), $request->validated());

        return ApiResponse::success(
            'Discount created successfully.',
            ['discount' => DiscountResource::make($discount)->resolve($request)],
            status: 201,
        );
    }

    public function show(int $discount): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('discount.manage', $shop);
        $discount = $this->discountService->find($shop, $discount);

        return ApiResponse::success('Discount retrieved successfully.', [
            'discount' => DiscountResource::make($discount)->resolve(request()),
        ]);
    }

    public function update(DiscountRequest $request, int $discount): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('discount.manage', $shop);
        $discount = $this->discountService->find($shop, $discount);
        $discount = $this->discountService->update($shop, $discount, $request->user(), $request->validated());

        return ApiResponse::success('Discount updated successfully.', [
            'discount' => DiscountResource::make($discount)->resolve($request),
        ]);
    }

    public function destroy(int $discount): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('discount.manage', $shop);
        $discount = $this->discountService->find($shop, $discount);
        $this->discountService->delete($shop, $discount, request()->user());

        return ApiResponse::success('Discount deleted successfully.');
    }
}
