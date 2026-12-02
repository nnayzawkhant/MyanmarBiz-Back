<?php

namespace App\Services\Product;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\StoredFile;
use App\Services\Audit\AuditService;
use App\Services\Subscription\SubscriptionService;
use App\Services\Tenant\TenantContext;
use App\Services\Tenant\TenantQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly TenantQuery $tenantQuery,
        private readonly SubscriptionService $subscriptions,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<Product>
     */
    public function paginateCurrentShop(array $filters): LengthAwarePaginator
    {
        return $this->applyFilters(
            $this->tenantQuery->forCurrentTenant(Product::query())->with(['category', 'images', 'inventory']),
            $filters,
            storefront: false,
        )->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<Product>
     */
    public function paginateStorefront(Shop $shop, array $filters): LengthAwarePaginator
    {
        $query = Product::query()
            ->forShop((int) $shop->getKey())
            ->active()
            ->with([
                'category',
                'images' => fn ($images) => $images
                    ->where('visibility', 'public')
                    ->where('category', 'product_image'),
                'inventory',
                'variants' => fn ($variants) => $variants->purchasable()
                    ->with(['optionValues.option', 'inventory']),
            ])
            ->where(function ($query): void {
                $query->whereNull('category_id')
                    ->orWhereHas('category', fn ($category) => $category->where('status', 'active'));
            })
            ->where(function (Builder $availability): void {
                $availability->where(function (Builder $standalone): void {
                    $standalone->whereDoesntHave('variantsIncludingDeleted')
                        ->where(function (Builder $stock): void {
                            $stock->where('track_inventory', false)
                                ->orWhere('allow_backorder', true)
                                ->orWhereHas('inventory', fn (Builder $inventory) => $inventory
                                    ->whereRaw('quantity > reserved_quantity'));
                        });
                })->orWhereHas('variants', fn (Builder $variants) => $variants->purchasable());
            });

        return $this->applyFilters($query, $filters, storefront: true)
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function findCurrentShopProduct(int $productId): Product
    {
        return $this->tenantQuery->forCurrentTenant(Product::query())
            ->with(['category', 'images', 'inventory', 'variants.optionValues.option', 'variants.inventory'])
            ->findOrFail($productId);
    }

    public function findStorefrontProduct(Shop $shop, string $slug): Product
    {
        return Product::query()
            ->forShop((int) $shop->getKey())
            ->active()
            ->where('slug', $slug)
            ->where(fn ($query) => $query
                ->whereNull('category_id')
                ->orWhereHas('category', fn ($category) => $category->where('status', 'active')))
            ->with([
                'category',
                'images' => fn ($images) => $images
                    ->where('visibility', 'public')
                    ->where('category', 'product_image'),
                'inventory',
                'variants' => fn ($variants) => $variants->purchasable()
                    ->with(['optionValues.option', 'inventory']),
            ])
            ->where(function (Builder $availability): void {
                $availability->where(function (Builder $standalone): void {
                    $standalone->whereDoesntHave('variantsIncludingDeleted')
                        ->where(function (Builder $stock): void {
                            $stock->where('track_inventory', false)
                                ->orWhere('allow_backorder', true)
                                ->orWhereHas('inventory', fn (Builder $inventory) => $inventory
                                    ->whereRaw('quantity > reserved_quantity'));
                        });
                })->orWhereHas('variants', fn (Builder $variants) => $variants->purchasable());
            })
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createCurrentShopProduct(array $attributes): Product
    {
        return DB::transaction(function () use ($attributes): Product {
            $shopId = $this->tenantContext->currentShopId();
            $shop = Shop::query()->lockForUpdate()->findOrFail($shopId);
            $this->subscriptions->assertLimit($shop, 'products_limit');
            $this->validateCategory($shopId, $attributes['category_id'] ?? null);
            $this->assertProductSkuAvailable($shopId, $attributes['sku']);
            $imageFileIds = $attributes['image_file_ids'] ?? [];
            unset($attributes['image_file_ids']);

            $product = Product::query()->create([
                ...$attributes,
                'shop_id' => $shopId,
                'slug' => $attributes['slug'] ?? $this->uniqueSlug($shopId, $attributes['name']),
                'status' => $attributes['status'] ?? 'draft',
                'cost_price' => $attributes['cost_price'] ?? '0.00',
                'is_featured' => $attributes['is_featured'] ?? false,
                'track_inventory' => $attributes['track_inventory'] ?? true,
                'allow_backorder' => $attributes['allow_backorder'] ?? false,
                'unit' => $attributes['unit'] ?? 'piece',
            ]);

            $this->syncImages($product, $imageFileIds, $shopId);
            $this->audit->record(
                'product.created',
                'products',
                $product,
                shop: $shop,
                newValues: $this->auditSnapshot($product),
            );

            return $product->load(['category', 'images']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateCurrentShopProduct(Product $product, array $attributes): Product
    {
        return DB::transaction(function () use ($product, $attributes): Product {
            $shopId = $this->tenantContext->currentShopId();
            $before = $this->auditSnapshot($product);
            $shop = Shop::query()->findOrFail($shopId);
            if (array_key_exists('category_id', $attributes)) {
                $this->validateCategory($shopId, $attributes['category_id']);
            }
            if (isset($attributes['sku'])) {
                $this->assertProductSkuAvailable($shopId, $attributes['sku'], $product->getKey());
            }

            $imageFileIds = $attributes['image_file_ids'] ?? null;
            unset($attributes['image_file_ids']);
            if (isset($attributes['name']) && ! isset($attributes['slug'])) {
                $attributes['slug'] = $this->uniqueSlug($shopId, $attributes['name'], $product->getKey());
            }

            $product->fill($attributes)->save();
            if ($imageFileIds !== null) {
                $this->syncImages($product, $imageFileIds, $shopId);
            }
            $this->audit->record(
                'product.updated',
                'products',
                $product,
                shop: $shop,
                oldValues: $before,
                newValues: $this->auditSnapshot($product),
            );

            return $product->refresh()->load(['category', 'images']);
        });
    }

    public function deleteCurrentShopProduct(Product $product): void
    {
        $product->delete();
    }

    /** @return array<string, mixed> */
    private function auditSnapshot(Product $product): array
    {
        return [
            'name' => $product->name,
            'slug' => $product->slug,
            'sku' => $product->sku,
            'category_id' => $product->category_id,
            'cost_price' => $product->cost_price,
            'selling_price' => $product->selling_price,
            'compare_price' => $product->compare_price,
            'status' => $product->status,
            'track_inventory' => $product->track_inventory,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Product>
     */
    private function applyFilters(Builder $query, array $filters, bool $storefront): Builder
    {
        if (isset($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        if (! $storefront && isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if ($storefront && (isset($filters['min_price']) || isset($filters['max_price']))) {
            $query->where(function (Builder $query) use ($filters): void {
                $query->where(function (Builder $standalone) use ($filters): void {
                    $standalone->whereDoesntHave('variantsIncludingDeleted');
                    $this->applyPriceBounds($standalone, 'selling_price', $filters);
                })->orWhereHas('variants', function (Builder $variants) use ($filters): void {
                    $variants->purchasable();
                    $this->applyPriceBounds($variants, 'price', $filters);
                });
            });
        } else {
            $this->applyPriceBounds($query, 'selling_price', $filters);
        }

        if (isset($filters['featured'])) {
            $query->where('is_featured', (bool) $filters['featured']);
        }

        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(function ($query) use ($search, $storefront): void {
                $query->where('name', 'like', $search)
                    ->orWhere('slug', 'like', $search)
                    ->orWhere('short_description', 'like', $search);

                if (! $storefront) {
                    $query->orWhere('sku', 'like', $search)
                        ->orWhere('barcode', 'like', $search)
                        ->orWhereHas('variants', fn (Builder $variants) => $variants
                            ->where('sku', 'like', $search)
                            ->orWhere('barcode', 'like', $search));
                }
            });
        }

        [$column, $direction] = $this->sort($filters['sort'] ?? 'name');

        return $query->orderBy($column, $direction)->orderBy('id');
    }

    private function validateCategory(int $shopId, ?int $categoryId): void
    {
        if ($categoryId === null) {
            return;
        }

        if (! Category::query()->forShop($shopId)->whereKey($categoryId)->exists()) {
            throw ValidationException::withMessages([
                'category_id' => ['The selected category does not belong to this shop.'],
            ]);
        }
    }

    private function assertProductSkuAvailable(int $shopId, string $sku, ?int $ignoreProductId = null): void
    {
        $variantSkuExists = ProductVariant::withTrashed()
            ->forShop($shopId)
            ->where('sku', $sku)
            ->exists();
        $productSkuExists = Product::withTrashed()
            ->forShop($shopId)
            ->where('sku', $sku)
            ->when($ignoreProductId, fn ($query) => $query->where('id', '!=', $ignoreProductId))
            ->exists();

        if ($variantSkuExists || $productSkuExists) {
            throw ValidationException::withMessages([
                'sku' => ['The SKU has already been used by a product or variant in this shop.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyPriceBounds(Builder $query, string $column, array $filters): void
    {
        if (isset($filters['min_price'])) {
            $query->where($column, '>=', $filters['min_price']);
        }

        if (isset($filters['max_price'])) {
            $query->where($column, '<=', $filters['max_price']);
        }
    }

    /**
     * @param  list<int>  $fileIds
     */
    private function syncImages(Product $product, array $fileIds, int $shopId): void
    {
        if ($fileIds !== [] && StoredFile::query()
            ->whereIn('id', $fileIds)
            ->where('shop_id', $shopId)
            ->where('category', 'product_image')
            ->where('visibility', 'public')
            ->count() !== count(array_unique($fileIds))) {
            throw ValidationException::withMessages([
                'image_file_ids' => ['Every product image must be a public product image owned by this shop.'],
            ]);
        }

        $product->images()->sync(collect($fileIds)->mapWithKeys(
            fn (int $fileId, int $index): array => [$fileId => [
                'shop_id' => $product->shop_id,
                'sort_order' => $index,
            ]],
        )->all());
    }

    private function uniqueSlug(int $shopId, string $name, ?int $ignoreId = null): string
    {
        $base = Str::limit(Str::slug($name), 180, '');
        $base = $base !== '' ? $base : 'product';
        $slug = $base;
        $suffix = 1;

        while (Product::withTrashed()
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
        $allowed = ['name', 'slug', 'sku', 'selling_price', 'created_at'];

        return [in_array($column, $allowed, true) ? $column : 'name', $direction];
    }
}
