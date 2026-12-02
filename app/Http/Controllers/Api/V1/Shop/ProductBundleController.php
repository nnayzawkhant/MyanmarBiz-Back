<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ProductBundle\ProductBundleListRequest;
use App\Http\Requests\Api\V1\ProductBundle\ProductBundleRequest;
use App\Http\Resources\Api\V1\Product\ProductBundleResource;
use App\Http\Responses\ApiResponse;
use App\Models\ProductBundle;
use App\Services\Product\ProductBundleService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class ProductBundleController extends Controller
{
    public function __construct(
        private readonly ProductBundleService $bundles,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(ProductBundleListRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('bundles.manage', $shop);
        $bundles = $this->bundles->paginate($shop, $request->validated());

        return ApiResponse::paginated(
            'Product bundles retrieved successfully.',
            $bundles,
            static fn (ProductBundle $bundle): array => ProductBundleResource::make($bundle)->resolve($request),
        );
    }

    public function store(ProductBundleRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('bundles.manage', $shop);
        $bundle = $this->bundles->create($shop, $request->validated());

        return ApiResponse::success(
            'Product bundle created successfully.',
            ['bundle' => ProductBundleResource::make($bundle)->resolve($request)],
            status: 201,
        );
    }

    public function show(int $bundle): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('bundles.manage', $shop);
        $bundle = $this->bundles->find($shop, $bundle);

        return ApiResponse::success('Product bundle retrieved successfully.', [
            'bundle' => ProductBundleResource::make($bundle)->resolve(request()),
        ]);
    }

    public function update(ProductBundleRequest $request, int $bundle): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('bundles.manage', $shop);
        $bundle = $this->bundles->find($shop, $bundle);
        $bundle = $this->bundles->update($shop, $bundle, $request->validated());

        return ApiResponse::success('Product bundle updated successfully.', [
            'bundle' => ProductBundleResource::make($bundle)->resolve($request),
        ]);
    }

    public function destroy(int $bundle): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('bundles.manage', $shop);
        $bundle = $this->bundles->find($shop, $bundle);
        $this->bundles->delete($shop, $bundle);

        return ApiResponse::success('Product bundle deleted successfully.');
    }
}
