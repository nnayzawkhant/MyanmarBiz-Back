<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Product\ProductListRequest;
use App\Http\Requests\Api\V1\Product\ProductRequest;
use App\Http\Resources\Api\V1\Product\ProductResource;
use App\Http\Responses\ApiResponse;
use App\Models\Product;
use App\Services\Product\ProductService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class ProductController extends Controller
{
    public function __construct(
        private readonly ProductService $productService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(ProductListRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('shop.products.view', $shop);
        $products = $this->productService->paginateCurrentShop($request->validated());

        return ApiResponse::paginated(
            'Products retrieved successfully.',
            $products,
            static fn (Product $product): array => ProductResource::make($product)->resolve($request),
        );
    }

    public function store(ProductRequest $request): JsonResponse
    {
        Gate::authorize('shop.products.create', $this->tenantContext->currentShop());
        $product = $this->productService->createCurrentShopProduct($request->validated());

        return ApiResponse::success(
            'Product created successfully.',
            ['product' => ProductResource::make($product)->resolve($request)],
            status: 201,
        );
    }

    public function show(int $product): JsonResponse
    {
        $product = $this->productService->findCurrentShopProduct($product);
        Gate::authorize('shop.products.view', $product->shop);

        return ApiResponse::success('Product retrieved successfully.', [
            'product' => ProductResource::make($product)->resolve(request()),
        ]);
    }

    public function update(ProductRequest $request, int $product): JsonResponse
    {
        $product = $this->productService->findCurrentShopProduct($product);
        Gate::authorize('shop.products.update', $product->shop);
        $product = $this->productService->updateCurrentShopProduct($product, $request->validated());

        return ApiResponse::success('Product updated successfully.', [
            'product' => ProductResource::make($product)->resolve($request),
        ]);
    }

    public function destroy(int $product): JsonResponse
    {
        $product = $this->productService->findCurrentShopProduct($product);
        Gate::authorize('shop.products.delete', $product->shop);
        $this->productService->deleteCurrentShopProduct($product);

        return ApiResponse::success('Product deleted successfully.');
    }
}
