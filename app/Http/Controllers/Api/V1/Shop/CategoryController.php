<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Category\CategoryListRequest;
use App\Http\Requests\Api\V1\Category\CategoryRequest;
use App\Http\Resources\Api\V1\Category\CategoryResource;
use App\Http\Responses\ApiResponse;
use App\Models\Category;
use App\Services\Category\CategoryService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class CategoryController extends Controller
{
    public function __construct(
        private readonly CategoryService $categoryService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(CategoryListRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('viewAny', [Category::class, $shop]);
        $categories = $this->categoryService->paginateCurrentShop($request->validated());

        return ApiResponse::paginated(
            'Categories retrieved successfully.',
            $categories,
            static fn (Category $category): array => CategoryResource::make($category)->resolve($request),
        );
    }

    public function store(CategoryRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('create', [Category::class, $shop]);
        $category = $this->categoryService->createCurrentShopCategory($request->validated());

        return ApiResponse::success(
            'Category created successfully.',
            ['category' => CategoryResource::make($category)->resolve($request)],
            status: 201,
        );
    }

    public function show(int $category): JsonResponse
    {
        $category = $this->categoryService->findCurrentShopCategory($category);
        Gate::authorize('view', $category);

        return ApiResponse::success('Category retrieved successfully.', [
            'category' => CategoryResource::make($category->load('childrenRecursive.image'))->resolve(request()),
        ]);
    }

    public function update(CategoryRequest $request, int $category): JsonResponse
    {
        $category = $this->categoryService->findCurrentShopCategory($category);
        Gate::authorize('update', $category);
        $category = $this->categoryService->updateCurrentShopCategory($category, $request->validated());

        return ApiResponse::success('Category updated successfully.', [
            'category' => CategoryResource::make($category)->resolve($request),
        ]);
    }

    public function destroy(int $category): JsonResponse
    {
        $category = $this->categoryService->findCurrentShopCategory($category);
        Gate::authorize('delete', $category);
        $this->categoryService->deleteCurrentShopCategory($category);

        return ApiResponse::success('Category deleted successfully.');
    }
}
