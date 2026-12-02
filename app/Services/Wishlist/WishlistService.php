<?php

namespace App\Services\Wishlist;

use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Models\WishlistItem;
use App\Services\Customer\StorefrontCustomerService;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WishlistService
{
    public function __construct(
        private readonly StorefrontCustomerService $storefrontCustomers,
    ) {}

    /** @return Collection<int, WishlistItem> */
    public function items(User $user, Shop $shop): Collection
    {
        return DB::transaction(function () use ($user, $shop): Collection {
            $customer = $this->storefrontCustomers->resolve($user, $shop, lock: true);

            return WishlistItem::query()
                ->where('shop_id', $shop->getKey())
                ->where('shop_customer_id', $customer->getKey())
                ->with([
                    'product' => fn (BelongsTo $products) => $products
                        ->withTrashed()
                        ->withCount('variantsIncludingDeleted')
                        ->with([
                            'category',
                            'images' => fn ($images) => $images
                                ->where('visibility', 'public')
                                ->where('category', 'product_image'),
                            'inventory',
                            'variants' => fn ($variants) => $variants->purchasable()
                                ->with(['optionValues.option', 'inventory']),
                        ]),
                ])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->each(function (WishlistItem $item): void {
                    if ($item->product) {
                        $item->product->setAttribute(
                            'wishlist_available',
                            $this->isAvailable($item->product),
                        );
                    }
                });
        });
    }

    /** @return array{item: WishlistItem, created: bool} */
    public function add(User $user, Shop $shop, int $productId): array
    {
        return DB::transaction(function () use ($user, $shop, $productId): array {
            $customer = $this->storefrontCustomers->resolve($user, $shop, lock: true);
            $product = Product::query()
                ->forShop((int) $shop->getKey())
                ->where('status', 'active')
                ->lockForUpdate()
                ->findOrFail($productId);

            if ($product->category_id !== null
                && ! Category::query()
                    ->forShop((int) $shop->getKey())
                    ->whereKey($product->category_id)
                    ->where('status', 'active')
                    ->exists()) {
                throw ValidationException::withMessages([
                    'product_id' => ['This product is not available in the storefront.'],
                ]);
            }

            $existing = WishlistItem::query()
                ->where('shop_id', $shop->getKey())
                ->where('shop_customer_id', $customer->getKey())
                ->where('product_id', $product->getKey())
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return ['item' => $this->loadItem($existing), 'created' => false];
            }

            $item = WishlistItem::query()->create([
                'shop_id' => $shop->getKey(),
                'shop_customer_id' => $customer->getKey(),
                'product_id' => $product->getKey(),
            ]);

            return ['item' => $this->loadItem($item), 'created' => true];
        }, 3);
    }

    public function remove(User $user, Shop $shop, int $itemId): void
    {
        DB::transaction(function () use ($user, $shop, $itemId): void {
            $customer = $this->storefrontCustomers->resolve($user, $shop, lock: true);
            WishlistItem::query()
                ->where('shop_id', $shop->getKey())
                ->where('shop_customer_id', $customer->getKey())
                ->lockForUpdate()
                ->findOrFail($itemId)
                ->delete();
        }, 3);
    }

    private function loadItem(WishlistItem $item): WishlistItem
    {
        $item->load([
            'product' => fn (BelongsTo $products) => $products
                ->withTrashed()
                ->withCount('variantsIncludingDeleted')
                ->with([
                    'category',
                    'images' => fn ($images) => $images
                        ->where('visibility', 'public')
                        ->where('category', 'product_image'),
                    'inventory',
                    'variants' => fn ($variants) => $variants->purchasable()
                        ->with(['optionValues.option', 'inventory']),
                ]),
        ]);
        if ($item->product) {
            $item->product->setAttribute('wishlist_available', $this->isAvailable($item->product));
        }

        return $item;
    }

    private function isAvailable(Product $product): bool
    {
        if (
            $product->trashed()
            || $product->status !== 'active'
            || ($product->category && $product->category->status !== 'active')
        ) {
            return false;
        }

        if ((int) $product->variants_including_deleted_count > 0) {
            return $product->variants->isNotEmpty();
        }

        return ! $product->track_inventory
            || $product->allow_backorder
            || (float) ($product->inventory?->available_quantity ?? 0) > 0;
    }

}
