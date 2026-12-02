<?php

namespace App\Services\Category;

use App\Models\Category;
use App\Models\Shop;
use App\Services\Tenant\TenantContext;
use App\Services\Tenant\TenantQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CategoryService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly TenantQuery $tenantQuery,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<Category>
     */
    public function paginateCurrentShop(array $filters): LengthAwarePaginator
    {
        $query = $this->tenantQuery->forCurrentTenant(Category::query())
            ->with('image');

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (array_key_exists('parent_id', $filters)) {
            $query->where('parent_id', $filters['parent_id']);
        }

        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn ($query) => $query
                ->where('name', 'like', $search)
                ->orWhere('slug', 'like', $search));
        }

        [$column, $direction] = $this->sort($filters['sort'] ?? 'sort_order');

        return $query->orderBy($column, $direction)
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<Category>
     */
    public function paginateStorefrontCategories(Shop $shop, array $filters): LengthAwarePaginator
    {
        $query = Category::query()
            ->forShop((int) $shop->getKey())
            ->active()
            ->whereNull('parent_id')
            ->with(['image', 'childrenRecursive.image']);

        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn ($query) => $query
                ->where('name', 'like', $search)
                ->orWhere('slug', 'like', $search));
        }

        [$column, $direction] = $this->sort($filters['sort'] ?? 'sort_order');

        return $query->orderBy($column, $direction)
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function findCurrentShopCategory(int $categoryId): Category
    {
        return $this->tenantQuery->forCurrentTenant(Category::query())
            ->with(['image', 'parent'])
            ->findOrFail($categoryId);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createCurrentShopCategory(array $attributes): Category
    {
        return DB::transaction(function () use ($attributes): Category {
            $shopId = $this->tenantContext->currentShopId();
            $parentId = $attributes['parent_id'] ?? null;
            $this->validateParent($shopId, $parentId);
            $slug = $attributes['slug'] ?? $this->uniqueSlug($shopId, $attributes['name']);

            $category = Category::query()->create([
                ...$attributes,
                'shop_id' => $shopId,
                'slug' => $slug,
                'status' => $attributes['status'] ?? 'active',
                'sort_order' => $attributes['sort_order'] ?? 0,
            ]);

            return $category->load(['image', 'parent']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateCurrentShopCategory(Category $category, array $attributes): Category
    {
        return DB::transaction(function () use ($category, $attributes): Category {
            $shopId = $this->tenantContext->currentShopId();
            $parentId = array_key_exists('parent_id', $attributes)
                ? $attributes['parent_id']
                : $category->parent_id;
            $this->validateParent($shopId, $parentId, $category);

            $category->fill($attributes);
            if (isset($attributes['name']) && ! isset($attributes['slug'])) {
                $category->slug = $this->uniqueSlug($shopId, $attributes['name'], $category->getKey());
            }
            $category->save();

            return $category->refresh()->load(['image', 'parent']);
        });
    }

    public function deleteCurrentShopCategory(Category $category): void
    {
        if ($category->children()->exists()) {
            throw ValidationException::withMessages([
                'category' => ['A category with child categories cannot be deleted.'],
            ]);
        }

        $category->delete();
    }

    private function validateParent(int $shopId, ?int $parentId, ?Category $category = null): void
    {
        if ($parentId === null) {
            return;
        }

        $parent = Category::query()
            ->forShop($shopId)
            ->find($parentId);

        if (! $parent) {
            throw ValidationException::withMessages([
                'parent_id' => ['The parent category must belong to this shop.'],
            ]);
        }

        if (! $category) {
            return;
        }

        $descendantIds = $this->descendantIds($category);
        if ((int) $parent->getKey() === (int) $category->getKey()
            || in_array((int) $parent->getKey(), $descendantIds, true)) {
            throw ValidationException::withMessages([
                'parent_id' => ['A category cannot be its own parent or a descendant of itself.'],
            ]);
        }
    }

    /**
     * @return list<int>
     */
    private function descendantIds(Category $category): array
    {
        $descendants = [];
        $pending = [$category->getKey()];

        while ($pending !== []) {
            $parentId = array_pop($pending);
            $childIds = Category::query()
                ->forShop((int) $category->shop_id)
                ->where('parent_id', $parentId)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            foreach ($childIds as $childId) {
                if (! in_array($childId, $descendants, true)) {
                    $descendants[] = $childId;
                    $pending[] = $childId;
                }
            }
        }

        return $descendants;
    }

    private function uniqueSlug(int $shopId, string $name, ?int $ignoreId = null): string
    {
        $base = Str::limit(Str::slug($name), 160, '');
        $base = $base !== '' ? $base : 'category';
        $slug = $base;
        $suffix = 1;

        while (Category::withTrashed()
            ->where('shop_id', $shopId)
            ->where('slug', $slug)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    /**
     * @return array{string, string}
     */
    private function sort(string $sort): array
    {
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');
        $allowed = ['name', 'slug', 'sort_order', 'status', 'created_at'];

        return [in_array($column, $allowed, true) ? $column : 'sort_order', $direction];
    }
}
