<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Product\StorefrontProductListRequest;
use App\Http\Resources\Api\V1\Product\ProductResource;
use App\Http\Responses\ApiResponse;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Product\ProductService;
use Illuminate\Http\JsonResponse;

class StorefrontProductController extends Controller
{
    public function __construct(private readonly ProductService $productService) {}

    public function index(StorefrontProductListRequest $request): JsonResponse
    {
        $shop = $this->resolvedShop($request->attributes->get('domain_resolution'));
        $products = $this->productService->paginateStorefront($shop, $request->validated());

        return ApiResponse::paginated(
            'Storefront products retrieved successfully.',
            $products,
            static fn (Product $product): array => ProductResource::make($product)->resolve($request),
        );
    }

    public function show(string $slug, StorefrontProductListRequest $request): JsonResponse
    {
        $shop = $this->resolvedShop($request->attributes->get('domain_resolution'));
        $product = $this->productService->findStorefrontProduct($shop, $slug);

        return ApiResponse::success('Storefront product retrieved successfully.', [
            'product' => ProductResource::make($product)->resolve($request),
        ]);
    }

    private function resolvedShop(mixed $resolution): Shop
    {
        $shop = is_array($resolution) ? ($resolution['shop'] ?? null) : null;
        abort_unless($shop instanceof Shop && $shop->status->value === 'active', 404);

        return $shop;
    }
}
