<?php

namespace App\Services\Product;

use App\Models\Product;
use App\Models\ProductBundle;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Tenant\TenantContext;
use App\Support\CartMoney;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductBundleService
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function paginate(Shop $shop, array $filters): LengthAwarePaginator
    {
        $query = ProductBundle::query()
            ->forShop((int) $shop->getKey())
            ->with(['items.product', 'items.variant', 'image']);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['featured'])) {
            $query->where('featured', filter_var($filters['featured'], FILTER_VALIDATE_BOOLEAN));
        }
        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn (Builder $builder) => $builder
                ->where('name', 'like', $search)
                ->orWhere('sku', 'like', $search));
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function find(Shop $shop, int $bundleId): ProductBundle
    {
        return ProductBundle::query()
            ->forShop((int) $shop->getKey())
            ->with(['items.product', 'items.variant', 'image'])
            ->findOrFail($bundleId);
    }

    public function create(Shop $shop, array $attributes): ProductBundle
    {
        return DB::transaction(function () use ($shop, $attributes): ProductBundle {
            $slug = isset($attributes['slug']) && trim((string) $attributes['slug']) !== ''
                ? Str::slug((string) $attributes['slug'])
                : Str::slug((string) $attributes['name']);
            $slug = $this->uniqueSlug($shop, $slug);
            $sellingPrice = $this->calculateSellingPrice($shop, $attributes);

            $bundle = ProductBundle::query()->create([
                'shop_id' => $shop->getKey(),
                'name' => trim((string) $attributes['name']),
                'slug' => $slug,
                'description' => $attributes['description'] ?? null,
                'sku' => $attributes['sku'] ?? null,
                'status' => $attributes['status'],
                'pricing_mode' => $attributes['pricing_mode'],
                'selling_price' => $sellingPrice,
                'discount_value' => $attributes['discount_value'] ?? '0.00',
                'starts_at' => $attributes['starts_at'] ?? null,
                'ends_at' => $attributes['ends_at'] ?? null,
                'featured' => (bool) ($attributes['featured'] ?? false),
                'image_file_id' => $attributes['image_file_id'] ?? null,
            ]);
            $this->syncItems($shop, $bundle, $attributes['items']);

            return $this->find($shop, (int) $bundle->getKey());
        }, 3);
    }

    public function update(Shop $shop, ProductBundle $bundle, array $attributes): ProductBundle
    {
        return DB::transaction(function () use ($shop, $bundle, $attributes): ProductBundle {
            $effective = [
                'name' => $attributes['name'] ?? $bundle->name,
                'description' => array_key_exists('description', $attributes) ? $attributes['description'] : $bundle->description,
                'sku' => array_key_exists('sku', $attributes) ? $attributes['sku'] : $bundle->sku,
                'status' => $attributes['status'] ?? $bundle->status,
                'pricing_mode' => $attributes['pricing_mode'] ?? $bundle->pricing_mode,
                'selling_price' => $attributes['selling_price'] ?? $bundle->selling_price,
                'discount_value' => $attributes['discount_value'] ?? $bundle->discount_value,
                'starts_at' => array_key_exists('starts_at', $attributes) ? $attributes['starts_at'] : $bundle->starts_at,
                'ends_at' => array_key_exists('ends_at', $attributes) ? $attributes['ends_at'] : $bundle->ends_at,
                'featured' => array_key_exists('featured', $attributes) ? (bool) $attributes['featured'] : $bundle->featured,
                'image_file_id' => array_key_exists('image_file_id', $attributes) ? $attributes['image_file_id'] : $bundle->image_file_id,
                'items' => $attributes['items'] ?? null,
            ];

            if (isset($effective['starts_at'], $effective['ends_at'])
                && strtotime((string) $effective['ends_at']) <= strtotime((string) $effective['starts_at'])) {
                throw ValidationException::withMessages(['ends_at' => ['The end date must be later than the start date.']]);
            }

            $sellingPrice = isset($attributes['items'])
                ? $this->calculateSellingPrice($shop, $effective)
                : (string) $effective['selling_price'];
            if ($effective['pricing_mode'] === 'fixed') {
                $sellingPrice = (string) ($attributes['selling_price'] ?? $effective['selling_price']);
            }

            $slug = $bundle->slug;
            if (isset($attributes['slug']) && trim((string) $attributes['slug']) !== '') {
                $slug = $this->uniqueSlug($shop, Str::slug((string) $attributes['slug']), $bundle->getKey());
            }

            $bundle->fill([
                'name' => $effective['name'],
                'slug' => $slug,
                'description' => $effective['description'],
                'sku' => $effective['sku'],
                'status' => $effective['status'],
                'pricing_mode' => $effective['pricing_mode'],
                'selling_price' => $sellingPrice,
                'discount_value' => $effective['discount_value'],
                'starts_at' => $effective['starts_at'],
                'ends_at' => $effective['ends_at'],
                'featured' => $effective['featured'],
                'image_file_id' => $effective['image_file_id'],
            ]);
            $bundle->save();
            if (isset($attributes['items'])) {
                $this->syncItems($shop, $bundle, $attributes['items']);
            }

            return $this->find($shop, (int) $bundle->getKey());
        }, 3);
    }

    public function delete(Shop $shop, ProductBundle $bundle): void
    {
        $bundle = ProductBundle::query()->forShop((int) $shop->getKey())->findOrFail($bundle->getKey());
        $bundle->delete();
    }

    private function syncItems(Shop $shop, ProductBundle $bundle, array $items): void
    {
        $bundle->items()->delete();
        foreach ($items as $index => $item) {
            $product = Product::query()->forShop((int) $shop->getKey())->where('status', 'active')->find($item['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(["items.{$index}.product_id" => ['The selected product is not active in this shop.']]);
            }
            $variantId = $item['product_variant_id'] ?? null;
            if ($variantId !== null) {
                $variant = ProductVariant::query()->where('shop_id', $shop->getKey())->where('product_id', $product->getKey())->find($variantId);
                if (! $variant) {
                    throw ValidationException::withMessages(["items.{$index}.product_variant_id" => ['The selected variant does not belong to this product and shop.']]);
                }
            }
            $bundle->items()->create([
                'shop_id' => $shop->getKey(),
                'product_id' => $product->getKey(),
                'product_variant_id' => $variantId,
                'quantity' => $item['quantity'],
            ]);
        }
    }

    private function calculateSellingPrice(Shop $shop, array $attributes): string
    {
        if (($attributes['pricing_mode'] ?? 'fixed') === 'fixed') {
            $price = $attributes['selling_price'] ?? null;
            if (! is_string($price) && ! is_numeric($price)) {
                throw ValidationException::withMessages(['selling_price' => ['A selling price is required for fixed bundles.']]);
            }

            return number_format((float) $price, 2, '.', '');
        }

        $items = $attributes['items'] ?? [];
        $combinedCents = 0;
        foreach ($items as $index => $item) {
            $product = Product::query()->forShop((int) $shop->getKey())->where('status', 'active')->find($item['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(["items.{$index}.product_id" => ['The selected product is not active in this shop.']]);
            }
            $price = $product->selling_price;
            if (! empty($item['product_variant_id'])) {
                $variant = ProductVariant::query()->where('shop_id', $shop->getKey())->where('product_id', $product->getKey())->find($item['product_variant_id']);
                if (! $variant) {
                    throw ValidationException::withMessages(["items.{$index}.product_variant_id" => ['The selected variant is invalid.']]);
                }
                $price = $variant->price;
            }
            $combinedCents += CartMoney::toCents((string) $price) * (float) $item['quantity'];
        }
        $discount = (float) ($attributes['discount_value'] ?? 0);
        if ($discount > 100) {
            throw ValidationException::withMessages(['discount_value' => ['Percentage discount cannot exceed 100 percent.']]);
        }
        $sellingCents = (int) round($combinedCents * (100 - $discount) / 100);
        if ($sellingCents <= 0) {
            throw ValidationException::withMessages(['selling_price' => ['The bundle selling price must be greater than zero.']]);
        }

        return CartMoney::fromCents($sellingCents);
    }

    private function uniqueSlug(Shop $shop, string $slug, ?int $exceptId = null): string
    {
        $slug = $slug ?: 'bundle';
        $candidate = $slug;
        $suffix = 2;
        while (ProductBundle::query()->forShop((int) $shop->getKey())
            ->where('slug', $candidate)
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists()) {
            $candidate = $slug.'-'.$suffix++;
        }

        return $candidate;
    }
}
