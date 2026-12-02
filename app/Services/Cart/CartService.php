<?php

namespace App\Services\Cart;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Services\Customer\StorefrontCustomerService;
use App\Services\Product\ProductVariantService;
use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CartService
{
    private const MAX_QUANTITY_UNITS = 999_999_999_999_999;

    public function __construct(
        private readonly Request $request,
        private readonly ProductVariantService $variantService,
        private readonly StorefrontCustomerService $storefrontCustomers,
    ) {}

    public function getCart(User $user): Cart
    {
        return DB::transaction(function () use ($user): Cart {
            $shop = $this->currentShop();
            $customerRelationship = $this->customerRelationship($user, $shop);
            $cart = $this->findOrCreateCart($customerRelationship, $shop);

            return $this->loadCart($cart);
        });
    }

    /**
     * @param  array{product_id: int, variant_id?: int|null, quantity: string|int|float}  $attributes
     */
    public function addItem(User $user, array $attributes): Cart
    {
        return DB::transaction(function () use ($user, $attributes): Cart {
            $shop = $this->currentShop();
            $customerRelationship = $this->customerRelationship($user, $shop);
            $cart = $this->findOrCreateCart($customerRelationship, $shop, lock: true);
            $product = $this->purchasableProduct($shop, (int) $attributes['product_id'], lock: true);
            $variant = $this->purchasableVariant($product, isset($attributes['variant_id'])
                ? (int) $attributes['variant_id']
                : null);
            $price = $this->variantService->resolvePrice($product, $variant?->getKey());
            $itemQuery = $this->cartItems($cart)->where('product_id', $product->getKey());
            $variant
                ? $itemQuery->where('product_variant_id', $variant->getKey())
                : $itemQuery->whereNull('product_variant_id');
            $item = $itemQuery->lockForUpdate()->first();

            $quantityUnits = InventoryQuantity::toUnits($attributes['quantity']);
            if ($item) {
                $quantityUnits += InventoryQuantity::toUnits((string) $item->quantity);
            }
            $this->assertQuantitySupported($quantityUnits);
            $this->assertAvailableInventory($product, $variant, $quantityUnits);

            if ($item) {
                $item->quantity = InventoryQuantity::fromUnits($quantityUnits);
                $item->unit_price = $price;
                $item->save();
            } else {
                $cart->items()->create([
                    'shop_id' => $shop->getKey(),
                    'product_id' => $product->getKey(),
                    'product_variant_id' => $variant?->getKey(),
                    'quantity' => InventoryQuantity::fromUnits($quantityUnits),
                    'unit_price' => $price,
                ]);
            }

            return $this->loadCart($cart);
        });
    }

    public function updateItem(User $user, int $itemId, string|int|float $quantity): Cart
    {
        return DB::transaction(function () use ($user, $itemId, $quantity): Cart {
            $cart = $this->getOrCreateCurrentCart($user, lock: true);
            $item = $this->cartItems($cart)->lockForUpdate()->findOrFail($itemId);
            $product = $this->purchasableProduct($this->currentShop(), (int) $item->product_id, lock: true);
            $variant = $this->purchasableVariant($product, $item->product_variant_id === null
                ? null
                : (int) $item->product_variant_id);
            $price = $this->variantService->resolvePrice($product, $variant?->getKey());
            $quantityUnits = InventoryQuantity::toUnits($quantity);
            $this->assertQuantitySupported($quantityUnits);
            $this->assertAvailableInventory($product, $variant, $quantityUnits);

            $item->quantity = InventoryQuantity::fromUnits($quantityUnits);
            $item->unit_price = $price;
            $item->save();

            return $this->loadCart($cart);
        });
    }

    public function removeItem(User $user, int $itemId): Cart
    {
        return DB::transaction(function () use ($user, $itemId): Cart {
            $cart = $this->getOrCreateCurrentCart($user, lock: true);
            $item = $this->cartItems($cart)->lockForUpdate()->findOrFail($itemId);
            $item->delete();

            return $this->loadCart($cart);
        });
    }

    public function clear(User $user): Cart
    {
        return DB::transaction(function () use ($user): Cart {
            $cart = $this->getOrCreateCurrentCart($user, lock: true);
            $this->cartItems($cart)->delete();

            return $this->loadCart($cart);
        });
    }

    private function currentShop(): Shop
    {
        $resolution = $this->request->attributes->get('domain_resolution');
        $shop = is_array($resolution) ? ($resolution['shop'] ?? null) : null;

        if (! $shop instanceof Shop || $shop->status->value !== 'active') {
            throw new NotFoundHttpException('No active shop is configured for this host.');
        }

        return $shop;
    }

    private function customerRelationship(User $user, Shop $shop): ShopCustomer
    {
        return $this->storefrontCustomers->resolve($user, $shop, lock: true);
    }

    private function findOrCreateCart(
        ShopCustomer $customer,
        Shop $shop,
        bool $lock = false,
    ): Cart {
        $query = Cart::query()
            ->where('shop_id', $shop->getKey())
            ->where('customer_id', $customer->customer_id);
        if ($lock) {
            $query->lockForUpdate();
        }

        $cart = $query->first();
        if (! $cart) {
            $cart = Cart::query()->create([
                'shop_id' => $shop->getKey(),
                'customer_id' => $customer->customer_id,
                'shop_customer_id' => $customer->getKey(),
                'currency' => $shop->currency,
            ]);
        } elseif ($cart->shop_customer_id !== $customer->getKey()) {
            $cart->shop_customer_id = $customer->getKey();
            $cart->currency = $shop->currency;
            $cart->save();
        }

        return $cart;
    }

    private function getOrCreateCurrentCart(User $user, bool $lock = false): Cart
    {
        $shop = $this->currentShop();
        $customer = $this->customerRelationship($user, $shop);

        return $this->findOrCreateCart($customer, $shop, $lock);
    }

    private function purchasableProduct(Shop $shop, int $productId, bool $lock = false): Product
    {
        $query = Product::query()
            ->forShop((int) $shop->getKey())
            ->where('status', 'active');
        if ($lock) {
            $query->lockForUpdate();
        }

        $product = $query->findOrFail($productId);
        if ($product->category_id !== null
            && ! Category::query()
                ->forShop((int) $shop->getKey())
                ->whereKey($product->category_id)
                ->where('status', 'active')
                ->exists()) {
            throw ValidationException::withMessages([
                'product_id' => ['This product is not available for purchase.'],
            ]);
        }

        return $product;
    }

    private function purchasableVariant(Product $product, ?int $variantId): ?ProductVariant
    {
        if ($variantId === null) {
            if ($product->variantsIncludingDeleted()->exists()) {
                throw ValidationException::withMessages([
                    'variant_id' => ['Select an available variant for this product.'],
                ]);
            }

            return null;
        }

        return $product->variants()
            ->where('status', 'active')
            ->whereKey($variantId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function assertAvailableInventory(
        Product $product,
        ?ProductVariant $variant,
        int $requestedUnits,
    ): void {
        if (! ($variant?->track_inventory ?? $product->track_inventory)
            || ($variant?->allow_backorder ?? $product->allow_backorder)) {
            return;
        }

        $inventoryQuery = Inventory::query()
            ->where('shop_id', $product->shop_id)
            ->where('product_id', $product->getKey());
        $variant
            ? $inventoryQuery->where('product_variant_id', $variant->getKey())
            : $inventoryQuery->whereNull('product_variant_id');

        $inventory = $inventoryQuery->lockForUpdate()->first();
        $availableUnits = $inventory
            ? InventoryQuantity::toUnits($inventory->available_quantity)
            : 0;

        if ($requestedUnits > $availableUnits) {
            throw ValidationException::withMessages([
                'quantity' => ['The requested quantity exceeds available inventory.'],
            ]);
        }
    }

    private function assertQuantitySupported(int $quantityUnits): void
    {
        if ($quantityUnits <= 0 || $quantityUnits > self::MAX_QUANTITY_UNITS) {
            throw ValidationException::withMessages([
                'quantity' => ['The requested quantity exceeds the supported amount.'],
            ]);
        }
    }

    /**
     * @return Builder<CartItem>
     */
    private function cartItems(Cart $cart): Builder
    {
        return CartItem::query()
            ->where('shop_id', $cart->shop_id)
            ->where('cart_id', $cart->getKey());
    }

    private function loadCart(Cart $cart): Cart
    {
        return Cart::query()
            ->with(['items.product', 'items.variant.optionValues.option'])
            ->findOrFail($cart->getKey());
    }
}
