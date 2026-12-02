<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Category\CategoryListRequest;
use App\Http\Resources\Api\V1\Category\CategoryResource;
use App\Http\Responses\ApiResponse;
use App\Models\Shop;
use App\Services\Category\CategoryService;
use Illuminate\Http\JsonResponse;

class StorefrontCategoryController extends Controller
{
    public function __construct(private readonly CategoryService $categoryService) {}

    public function index(CategoryListRequest $request): JsonResponse
    {
        $resolution = $request->attributes->get('domain_resolution');
        $shop = $resolution['shop'] ?? null;
        abort_unless($shop instanceof Shop && $shop->status->value === 'active', 404);

        $categories = $this->categoryService->paginateStorefrontCategories($shop, $request->validated());

        return ApiResponse::paginated(
            'Storefront categories retrieved successfully.',
            $categories,
            static fn ($category): array => CategoryResource::make($category)->resolve($request),
        );
    }
}
