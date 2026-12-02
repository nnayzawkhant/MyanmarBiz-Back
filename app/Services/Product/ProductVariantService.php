<?php

namespace App\Services\Product;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductVariantOption;
use App\Models\ProductVariantOptionValue;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductVariantService
{
    public function resolvePrice(Product $product, ?int $variantId = null): string
    {
        if ($product->status !== 'active') {
            throw ValidationException::withMessages([
                'product' => ['This product is not available for purchase.'],
            ]);
        }

        if ($variantId !== null) {
            return $product->variants()
                ->where('status', 'active')
                ->findOrFail($variantId)
                ->price;
        }

        if ($product->variantsIncludingDeleted()->exists()) {
            throw ValidationException::withMessages([
                'variant_id' => ['Select an available variant for this product.'],
            ]);
        }

        return $product->selling_price;
    }

    public function resolvePurchasablePrice(Product $product, ?int $variantId = null): string
    {
        $price = $this->resolvePrice($product, $variantId);

        if ($variantId !== null && ! $product->variants()->purchasable()->whereKey($variantId)->exists()) {
            throw ValidationException::withMessages([
                'variant_id' => ['This product variant is not available for purchase.'],
            ]);
        }

        return $price;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<ProductVariant>
     */
    public function paginate(Product $product, array $filters): LengthAwarePaginator
    {
        $query = $product->variants()->with(['optionValues.option', 'inventory']);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $sort = $filters['sort'] ?? 'sku';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');
        $allowed = ['sku', 'price', 'available_quantity', 'created_at'];

        if ($column === 'available_quantity') {
            $query->leftJoin('inventories as variant_inventory', function ($join): void {
                $join->on('variant_inventory.shop_id', '=', 'product_variants.shop_id')
                    ->on('variant_inventory.product_variant_id', '=', 'product_variants.id');
            })->select('product_variants.*')
                ->orderByRaw(
                    '(COALESCE(variant_inventory.quantity, 0) - COALESCE(variant_inventory.reserved_quantity, 0)) '.$direction,
                );
        } else {
            $query->orderBy(in_array($column, $allowed, true) ? $column : 'sku', $direction);
        }

        return $query
            ->orderBy('product_variants.id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(Product $product, array $attributes): ProductVariant
    {
        return DB::transaction(function () use ($product, $attributes): ProductVariant {
            $shopId = (int) $product->shop_id;
            $this->assertSkuAvailable($shopId, $attributes['sku']);
            $options = $attributes['options'] ?? [];
            $this->assertUniqueOptionCombination($product, $options);
            unset($attributes['options']);

            $variant = $product->variants()->create([
                ...$attributes,
                'shop_id' => $shopId,
                'cost_price' => $attributes['cost_price'] ?? '0.00',
                'track_inventory' => $attributes['track_inventory'] ?? true,
                'allow_backorder' => $attributes['allow_backorder'] ?? false,
                'status' => $attributes['status'] ?? 'active',
            ]);

            $this->syncOptionValues($product, $variant, $options);

            return $variant->load(['optionValues.option', 'inventory']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Product $product, ProductVariant $variant, array $attributes): ProductVariant
    {
        return DB::transaction(function () use ($product, $variant, $attributes): ProductVariant {
            if (isset($attributes['sku'])) {
                $this->assertSkuAvailable((int) $product->shop_id, $attributes['sku'], $variant->getKey());
            }

            $options = $attributes['options'] ?? null;
            if ($options !== null) {
                $this->assertUniqueOptionCombination($product, $options, $variant->getKey());
            }
            unset($attributes['options']);
            $variant->fill($attributes)->save();

            if ($options !== null) {
                $this->syncOptionValues($product, $variant, $options);
            }

            return $variant->refresh()->load(['optionValues.option', 'inventory']);
        });
    }

    public function delete(ProductVariant $variant): void
    {
        $variant->delete();
    }

    /**
     * @param  array<string, string>  $values
     */
    private function syncOptionValues(Product $product, ProductVariant $variant, array $values): void
    {
        ProductVariantOptionValue::query()
            ->where('shop_id', $product->shop_id)
            ->where('product_variant_id', $variant->getKey())
            ->delete();

        foreach ($values as $name => $value) {
            $name = trim((string) $name);
            $value = trim($value);
            if ($name === '' || $value === '') {
                throw ValidationException::withMessages([
                    'options' => ['Option names and values cannot be empty.'],
                ]);
            }

            $option = ProductVariantOption::query()->firstOrCreate(
                [
                    'shop_id' => $product->shop_id,
                    'product_id' => $product->getKey(),
                    'name' => $name,
                ],
                ['sort_order' => 0],
            );

            ProductVariantOptionValue::query()->create([
                'shop_id' => $product->shop_id,
                'product_id' => $product->getKey(),
                'product_variant_id' => $variant->getKey(),
                'product_variant_option_id' => $option->getKey(),
                'value' => $value,
            ]);
        }
    }

    private function assertSkuAvailable(int $shopId, string $sku, ?int $ignoreVariantId = null): void
    {
        $productSkuExists = Product::withTrashed()
            ->forShop($shopId)
            ->where('sku', $sku)
            ->exists();
        $variantSkuExists = ProductVariant::withTrashed()
            ->forShop($shopId)
            ->where('sku', $sku)
            ->when($ignoreVariantId, fn ($query) => $query->where('id', '!=', $ignoreVariantId))
            ->exists();

        if ($productSkuExists || $variantSkuExists) {
            throw ValidationException::withMessages([
                'sku' => ['The SKU has already been used by a product or variant in this shop.'],
            ]);
        }
    }

    /**
     * @param  array<string, string>  $options
     */
    private function assertUniqueOptionCombination(
        Product $product,
        array $options,
        ?int $ignoreVariantId = null,
    ): void {
        if ($options === []) {
            return;
        }

        $combination = $this->normalizeOptions($options);
        $duplicate = $product->variants()
            ->with('optionValues.option')
            ->when($ignoreVariantId, fn ($query) => $query->where('id', '!=', $ignoreVariantId))
            ->get()
            ->contains(function (ProductVariant $variant) use ($combination): bool {
                $existing = $variant->optionValues->mapWithKeys(
                    fn ($value): array => [$value->option->name => $value->value],
                )->all();

                return $existing !== []
                    && $this->normalizeOptions($existing) === $combination;
            });

        if ($duplicate) {
            throw ValidationException::withMessages([
                'options' => ['A variant with this option combination already exists.'],
            ]);
        }
    }

    /**
     * @param  array<string, string>  $options
     * @return array<string, string>
     */
    private function normalizeOptions(array $options): array
    {
        $normalized = [];
        foreach ($options as $name => $value) {
            $normalized[mb_strtolower(trim((string) $name))] = mb_strtolower(trim($value));
        }
        ksort($normalized);

        return $normalized;
    }
}
