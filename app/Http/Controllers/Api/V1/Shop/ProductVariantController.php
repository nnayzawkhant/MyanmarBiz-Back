<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Product\ProductVariantListRequest;
use App\Http\Requests\Api\V1\Product\ProductVariantRequest;
use App\Http\Resources\Api\V1\Product\ProductVariantResource;
use App\Http\Responses\ApiResponse;
use App\Models\ProductVariant;
use App\Services\Product\ProductService;
use App\Services\Product\ProductVariantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class ProductVariantController extends Controller
{
    public function __construct(
        private readonly ProductService $productService,
        private readonly ProductVariantService $variantService,
    ) {}

    public function index(ProductVariantListRequest $request, int $product): JsonResponse
    {
        $product = $this->productService->findCurrentShopProduct($product);
        Gate::authorize('viewAny', [ProductVariant::class, $product]);
        $variants = $this->variantService->paginate($product, $request->validated());

        return ApiResponse::paginated(
            'Product variants retrieved successfully.',
            $variants,
            static fn (ProductVariant $variant): array => ProductVariantResource::make($variant)->resolve($request),
        );
    }

    public function store(ProductVariantRequest $request, int $product): JsonResponse
    {
        $product = $this->productService->findCurrentShopProduct($product);
        Gate::authorize('create', [ProductVariant::class, $product]);
        $variant = $this->variantService->create($product, $request->validated());

        return ApiResponse::success(
            'Product variant created successfully.',
            ['variant' => ProductVariantResource::make($variant)->resolve($request)],
            status: 201,
        );
    }

    public function update(ProductVariantRequest $request, int $product, int $variant): JsonResponse
    {
        $product = $this->productService->findCurrentShopProduct($product);
        Gate::authorize('update', [ProductVariant::class, $product]);
        $variant = $product->variants()->findOrFail($variant);
        $variant = $this->variantService->update($product, $variant, $request->validated());

        return ApiResponse::success('Product variant updated successfully.', [
            'variant' => ProductVariantResource::make($variant)->resolve($request),
        ]);
    }

    public function destroy(int $product, int $variant): JsonResponse
    {
        $product = $this->productService->findCurrentShopProduct($product);
        Gate::authorize('delete', [ProductVariant::class, $product]);
        $variant = $product->variants()->findOrFail($variant);
        $this->variantService->delete($variant);

        return ApiResponse::success('Product variant deleted successfully.');
    }
}
