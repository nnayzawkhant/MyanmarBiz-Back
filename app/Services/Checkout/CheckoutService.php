<?php

namespace App\Services\Checkout;

use App\Enums\OrderStatus;
use App\Enums\UserStatus;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\CheckoutIdempotency;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\ShopSetting;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\Discount\DiscountCalculationService;
use App\Services\Inventory\InventoryService;
use App\Services\Notification\BusinessNotificationService;
use App\Services\Product\ProductVariantService;
use App\Support\CartMoney;
use App\Support\InventoryQuantity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CheckoutService
{
    public function __construct(
        private readonly ProductVariantService $variantService,
        private readonly InventoryService $inventoryService,
        private readonly DiscountCalculationService $discountCalculator,
        private readonly BusinessNotificationService $notifications,
        private readonly AuditService $audit,
    ) {}

    /**
     * @return array{addresses: Collection<int, CustomerAddress>, payment_options: list<array{code: string, label: string, requires_proof: bool, instructions: ?string, deposit_percentage?: string, pay_now_amount: string, cod_amount: string}>, pricing: array<string, string>}
     */
    public function prepare(User $user, Shop $shop): array
    {
        $this->assertCustomerCanCheckout($user, $shop);
        $shopCustomer = $this->shopCustomerFor($user, $shop);

        if (! $this->checkoutEnabled($shop)) {
            abort(403, 'Checkout is currently unavailable for this shop.');
        }

        return DB::transaction(function () use ($shop, $shopCustomer): array {
            $cart = Cart::query()
                ->where('shop_id', $shop->getKey())
                ->where('customer_id', $shopCustomer->customer_id)
                ->where('shop_customer_id', $shopCustomer->getKey())
                ->lockForUpdate()
                ->first();
            $cartItems = $cart?->items()
                ->orderBy('product_id')
                ->orderBy('product_variant_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get() ?? collect();

            if ($cartItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'cart' => ['The cart has no items to check out.'],
                ]);
            }

            $lines = $this->validateAndPriceLines($cartItems, $shop);
            $pricing = $this->calculateOrderPricing($shop, $shopCustomer, $lines, null);

            return [
                'addresses' => $shopCustomer->addresses()->get(),
                'payment_options' => $this->paymentOptions($shop, $pricing['total_cents']),
                'pricing' => [
                    'currency' => $shop->currency,
                    'subtotal' => CartMoney::fromCents($pricing['subtotal_cents']),
                    'discount' => CartMoney::fromCents($pricing['discount_cents']),
                    'shipping_fee' => CartMoney::fromCents($pricing['shipping_cents']),
                    'tax' => CartMoney::fromCents($pricing['tax_cents']),
                    'grand_total' => CartMoney::fromCents($pricing['total_cents']),
                ],
            ];
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createAddress(User $user, Shop $shop, array $attributes): CustomerAddress
    {
        $this->assertCustomerCanCheckout($user, $shop);

        return DB::transaction(function () use ($user, $shop, $attributes): CustomerAddress {
            $shopCustomer = $this->shopCustomerFor($user, $shop, lock: true);
            $isFirstAddress = ! $shopCustomer->addresses()->exists();
            $isDefault = ($attributes['is_default'] ?? false) || $isFirstAddress;

            if ($isDefault) {
                $shopCustomer->addresses()->update(['is_default' => false]);
            }

            return $shopCustomer->addresses()->create([
                ...$attributes,
                'shop_id' => $shop->getKey(),
                'label' => $attributes['label'] ?? 'home',
                'country' => strtoupper($attributes['country'] ?? 'MM'),
                'is_default' => $isDefault,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateAddress(
        User $user,
        Shop $shop,
        int $addressId,
        array $attributes,
    ): CustomerAddress {
        $this->assertCustomerCanCheckout($user, $shop);

        return DB::transaction(function () use ($user, $shop, $addressId, $attributes): CustomerAddress {
            $shopCustomer = $this->shopCustomerFor($user, $shop, lock: true);
            $address = $shopCustomer->addresses()->lockForUpdate()->findOrFail($addressId);

            if (($attributes['is_default'] ?? false) === true) {
                $shopCustomer->addresses()->whereKeyNot($address->getKey())->update(['is_default' => false]);
            }

            $address->fill($attributes)->save();

            return $address->refresh();
        });
    }

    /**
     * @param  array{idempotency_key: string, customer_address_id: int, payment_method: string, discount_code?: ?string, customer_note?: ?string}  $attributes
     * @return array{order: Order, pricing: array<string, string>, payment_options: list<array{code: string, label: string, requires_proof: bool, instructions: ?string, deposit_percentage?: string, pay_now_amount: string, cod_amount: string}>}
     */
    public function checkout(User $user, Shop $shop, array $attributes): array
    {
        $this->assertCustomerCanCheckout($user, $shop);
        $shopCustomer = $this->shopCustomerFor($user, $shop);

        $keyHash = hash('sha256', $attributes['idempotency_key']);
        $requestHash = $this->requestHash($attributes);

        try {
            return DB::transaction(function () use (
                $user,
                $shop,
                $shopCustomer,
                $attributes,
                $keyHash,
                $requestHash,
            ): array {
                $existing = CheckoutIdempotency::query()
                    ->where('shop_id', $shop->getKey())
                    ->where('customer_id', $shopCustomer->customer_id)
                    ->where('key_hash', $keyHash)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return $this->replayOrReject($existing, $requestHash);
                }

                CheckoutIdempotency::query()->create([
                    'shop_id' => $shop->getKey(),
                    'customer_id' => $shopCustomer->customer_id,
                    'key_hash' => $keyHash,
                    'request_hash' => $requestHash,
                ]);

                if (! $this->checkoutEnabled($shop)) {
                    abort(403, 'Checkout is currently unavailable for this shop.');
                }

                $cart = Cart::query()
                    ->where('shop_id', $shop->getKey())
                    ->where('customer_id', $shopCustomer->customer_id)
                    ->where('shop_customer_id', $shopCustomer->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $cart) {
                    throw new NotFoundHttpException('No cart exists for this shop and customer.');
                }

                $address = CustomerAddress::query()
                    ->where('shop_id', $shop->getKey())
                    ->where('shop_customer_id', $shopCustomer->getKey())
                    ->findOrFail((int) $attributes['customer_address_id']);
                $cartItems = $cart->items()
                    ->orderBy('product_id')
                    ->orderBy('product_variant_id')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                if ($cartItems->isEmpty()) {
                    throw ValidationException::withMessages([
                        'cart' => ['The cart has no items to check out.'],
                    ]);
                }

                $lines = $this->validateAndPriceLines($cartItems, $shop);
                $pricing = $this->calculateOrderPricing(
                    $shop,
                    $shopCustomer,
                    $lines,
                    $attributes['discount_code'] ?? null,
                );
                $discount = $pricing['discount'];
                $lineDiscounts = $pricing['line_discount_cents'];
                $subtotalCents = $pricing['subtotal_cents'];
                $discountCents = $pricing['discount_cents'];
                $shippingCents = $pricing['shipping_cents'];
                $taxCents = $pricing['tax_cents'];
                $totalCents = $pricing['total_cents'];
                $paymentOptions = $this->paymentOptions($shop, $totalCents);
                $paymentMethod = $attributes['payment_method'];
                $paymentOption = collect($paymentOptions)->firstWhere('code', $paymentMethod);
                if (! $paymentOption) {
                    throw ValidationException::withMessages([
                        'payment_method' => ['The selected payment method is not available for this shop.'],
                    ]);
                }

                $order = Order::query()->create([
                    'shop_id' => $shop->getKey(),
                    'customer_id' => $shopCustomer->customer_id,
                    'shop_customer_id' => $shopCustomer->getKey(),
                    'discount_id' => $discount['model']?->getKey(),
                    'order_number' => $this->newOrderNumber($shop),
                    'status' => 'pending',
                    'payment_status' => 'pending',
                    'payment_method' => $paymentMethod,
                    'currency' => $shop->currency,
                    'subtotal' => CartMoney::fromCents($subtotalCents),
                    'discount_total' => CartMoney::fromCents($discountCents),
                    'shipping_fee' => CartMoney::fromCents($shippingCents),
                    'tax_total' => CartMoney::fromCents($taxCents),
                    'total' => CartMoney::fromCents($totalCents),
                    'discount_code' => $discount['model']?->code,
                    'shipping_address' => $this->addressSnapshot($address),
                    'customer_name' => $address->recipient_name,
                    'customer_phone' => $address->phone ?? $shopCustomer->phone,
                    'customer_email' => $shopCustomer->email,
                    'customer_note' => $attributes['customer_note'] ?? null,
                    'placed_at' => now(),
                ]);
                $order->payment()->create([
                    'shop_id' => $shop->getKey(),
                    'customer_id' => $shopCustomer->customer_id,
                    'method' => $paymentMethod,
                    'method_label' => $paymentOption['label'],
                    'instructions' => $paymentOption['instructions'],
                    'status' => 'pending',
                    'currency' => $shop->currency,
                    'amount' => $paymentMethod === 'deposit_cod'
                        ? $paymentOption['pay_now_amount']
                        : CartMoney::fromCents($totalCents),
                    'requires_proof' => $paymentOption['requires_proof'],
                ]);
                $order->statusHistories()->create([
                    'shop_id' => $shop->getKey(),
                    'from_status' => null,
                    'to_status' => OrderStatus::Pending,
                    'source' => 'checkout',
                    'note' => 'Order placed by customer.',
                    'changed_by' => $user->getKey(),
                ]);
                $this->audit->record('order.created', 'orders', $order, $user, $shop, newValues: [
                    'order_number' => $order->order_number,
                    'status' => $order->status->value,
                    'total' => $order->total,
                    'payment_method' => $order->payment_method,
                ]);
                $this->notifications->notifyShopTeam(
                    $shop,
                    'new_order',
                    'New order received',
                    "Order {$order->order_number} was placed.",
                    url: '/api/v1/shop/orders/'.$order->getKey(),
                    context: ['order_id' => $order->getKey(), 'order_number' => $order->order_number],
                );
                $customerUser = $shopCustomer->customer?->user;
                if ($customerUser) {
                    $this->notifications->notifyUser(
                        $customerUser,
                        'new_order',
                        'Order placed',
                        "Your order {$order->order_number} was placed successfully.",
                        (int) $shop->getKey(),
                        '/api/v1/orders/'.$order->getKey(),
                        ['order_id' => $order->getKey(), 'order_number' => $order->order_number],
                    );
                }

                foreach ($lines as $index => $line) {
                    /** @var Product $product */
                    $product = $line['product'];
                    /** @var ProductVariant|null $variant */
                    $variant = $line['variant'];
                    $order->items()->create([
                        'shop_id' => $shop->getKey(),
                        'product_id' => $product->getKey(),
                        'product_variant_id' => $variant?->getKey(),
                        'product_name' => $product->name,
                        'sku' => $variant?->sku ?? $product->sku,
                        'variant_options' => $line['variant_options'],
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['unit_price'],
                        'cost_price' => $variant?->cost_price ?? $product->cost_price,
                        'discount' => CartMoney::fromCents($lineDiscounts[$index]),
                        'subtotal' => CartMoney::fromCents($line['subtotal_cents']),
                    ]);

                    if ($variant?->track_inventory ?? $product->track_inventory) {
                        $this->inventoryService->reserve(
                            $product,
                            $variant,
                            $line['quantity'],
                            'Storefront checkout order '.$order->order_number,
                            'order',
                            (int) $order->getKey(),
                            $user,
                        );
                    }
                }

                if ($discount['model']) {
                    $discount['model']->increment('usage_count');
                }

                $cart->items()->delete();
                CheckoutIdempotency::query()
                    ->where('shop_id', $shop->getKey())
                    ->where('customer_id', $shopCustomer->customer_id)
                    ->where('key_hash', $keyHash)
                    ->update(['order_id' => $order->getKey()]);

                return [
                    'order' => $order->load('items', 'payment'),
                    'pricing' => $this->pricing($order),
                    'payment_options' => $paymentOptions,
                ];
            }, 3);
        } catch (QueryException $exception) {
            $existing = CheckoutIdempotency::query()
                ->where('shop_id', $shop->getKey())
                ->where('customer_id', $shopCustomer->customer_id)
                ->where('key_hash', $keyHash)
                ->first();

            if (! $existing) {
                throw $exception;
            }

            return $this->replayOrReject($existing, $requestHash);
        }
    }

    private function assertCustomerCanCheckout(User $user, Shop $shop): void
    {
        if ($user->status !== UserStatus::Active || ! $user->hasPermission('customer.cart.manage')) {
            abort(403, 'An active customer account is required to check out.');
        }

        $shopResolution = $shop->status->value === 'active';
        if (! $shopResolution) {
            throw new NotFoundHttpException('No active shop is configured for this host.');
        }

        if (! Customer::query()->where('user_id', $user->getKey())->exists()) {
            throw new NotFoundHttpException('No customer profile exists for this account.');
        }
    }

    private function shopCustomerFor(User $user, Shop $shop, bool $lock = false): ShopCustomer
    {
        $query = ShopCustomer::query()
            ->where('shop_id', $shop->getKey())
            ->whereHas('customer', fn ($customerQuery) => $customerQuery->where('user_id', $user->getKey()))
            ->where('status', 'active');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first()
            ?? throw new NotFoundHttpException('No customer profile exists for this shop.');
    }

    /**
     * @param  Collection<int, CartItem>  $cartItems
     * @return list<array{product: Product, variant: ProductVariant|null, quantity: string, unit_price: string, subtotal_cents: int, variant_options: array<string, string>}>
     */
    private function validateAndPriceLines(Collection $cartItems, Shop $shop): array
    {
        $lines = [];
        foreach ($cartItems as $cartItem) {
            $product = Product::query()
                ->forShop((int) $shop->getKey())
                ->where('status', 'active')
                ->lockForUpdate()
                ->findOrFail($cartItem->product_id);

            if ($product->category_id !== null
                && ! Category::query()
                    ->forShop((int) $shop->getKey())
                    ->where('status', 'active')
                    ->whereKey($product->category_id)
                    ->exists()) {
                throw ValidationException::withMessages([
                    'cart' => ['A product category is no longer available.'],
                ]);
            }

            $variant = null;
            if ($cartItem->product_variant_id !== null) {
                $variant = $product->variants()
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->findOrFail($cartItem->product_variant_id);
            } elseif ($product->variantsIncludingDeleted()->exists()) {
                throw ValidationException::withMessages([
                    'cart' => ['A product variant selection is required.'],
                ]);
            }

            $price = $this->variantService->resolvePrice($product, $variant?->getKey());
            if (CartMoney::toCents((string) $cartItem->unit_price) !== CartMoney::toCents($price)) {
                throw ValidationException::withMessages([
                    'cart' => ['A product price has changed. Review your cart before checking out.'],
                ]);
            }

            $quantityUnits = InventoryQuantity::toUnits((string) $cartItem->quantity);
            $this->assertStockAvailable($product, $variant, $quantityUnits);
            $subtotal = CartMoney::lineTotal($price, (string) $cartItem->quantity);
            $optionValues = $variant
                ? $variant->optionValues()->with('option')->get()
                : collect();

            $lines[] = [
                'product' => $product,
                'variant' => $variant,
                'quantity' => (string) $cartItem->quantity,
                'unit_price' => $price,
                'cost_price' => $variant?->cost_price ?? $product->cost_price,
                'subtotal_cents' => CartMoney::toCents($subtotal),
                'variant_options' => $optionValues->mapWithKeys(
                    fn ($value): array => [$value->option->name => $value->value],
                )->all(),
            ];
        }

        return $lines;
    }

    private function assertStockAvailable(Product $product, ?ProductVariant $variant, int $quantityUnits): void
    {
        if (! ($variant?->track_inventory ?? $product->track_inventory)
            || ($variant?->allow_backorder ?? $product->allow_backorder)) {
            return;
        }

        $query = Inventory::query()
            ->where('shop_id', $product->shop_id)
            ->where('product_id', $product->getKey());
        $variant
            ? $query->where('product_variant_id', $variant->getKey())
            : $query->whereNull('product_variant_id');
        $inventory = $query->lockForUpdate()->first();
        $availableUnits = $inventory
            ? InventoryQuantity::toUnits($inventory->available_quantity)
            : 0;

        if ($quantityUnits > $availableUnits) {
            throw ValidationException::withMessages([
                'cart' => ['There is not enough stock to complete this order.'],
            ]);
        }
    }

    /**
     * @param  list<array{product: Product, variant: ProductVariant|null, quantity: string, unit_price: string, subtotal_cents: int, variant_options: array<string, string>}>  $lines
     * @return array{subtotal_cents: int, discount_cents: int, line_discount_cents: list<int>, shipping_cents: int, tax_cents: int, total_cents: int, discount: array<string, mixed>}
     */
    private function calculateOrderPricing(
        Shop $shop,
        ShopCustomer $shopCustomer,
        array $lines,
        ?string $discountCode,
    ): array {
        $subtotalCents = CartMoney::toCents(CartMoney::sum(array_map(
            static fn (array $line): string => CartMoney::fromCents($line['subtotal_cents']),
            $lines,
        )));
        $discount = $this->discountCalculator->calculate(
            $shop,
            $shopCustomer,
            $discountCode,
            $subtotalCents,
            $lines,
        );
        $discountCents = $discount['amount_cents'];
        $shippingCents = CartMoney::toCents($this->configuredAmount($shop, 'checkout.shipping_fee', '0.00'));
        $taxCents = $this->calculateTax(
            max(0, $subtotalCents - $discountCents),
            $this->configuredAmount($shop, 'checkout.tax_rate', '0.00'),
        );
        $totalCents = CartMoney::toCents(CartMoney::sum([
            CartMoney::fromCents($subtotalCents - $discountCents),
            CartMoney::fromCents($shippingCents),
            CartMoney::fromCents($taxCents),
        ]));

        if ($totalCents < 0) {
            throw ValidationException::withMessages([
                'cart' => ['The calculated order total is invalid.'],
            ]);
        }

        return [
            'subtotal_cents' => $subtotalCents,
            'discount_cents' => $discountCents,
            'line_discount_cents' => $discount['line_discount_cents'],
            'shipping_cents' => $shippingCents,
            'tax_cents' => $taxCents,
            'total_cents' => $totalCents,
            'discount' => $discount,
        ];
    }

    private function calculateTax(int $taxableCents, string $rate): int
    {
        if (! preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', $rate)) {
            throw ValidationException::withMessages([
                'tax' => ['The shop tax rate is invalid.'],
            ]);
        }

        $basisPoints = CartMoney::toCents($rate);
        if ($basisPoints > 10000) {
            throw ValidationException::withMessages([
                'tax' => ['The shop tax rate must be between zero and one hundred percent.'],
            ]);
        }

        return self::multiplyAndRound($taxableCents, $basisPoints, 10000);
    }

    private static function multiplyAndRound(int $amount, int $rate, int $divisor): int
    {
        if ($rate !== 0 && $amount > intdiv(PHP_INT_MAX - intdiv($divisor, 2), $rate)) {
            throw ValidationException::withMessages([
                'total' => ['The calculated order total exceeds the supported amount.'],
            ]);
        }

        return intdiv(($amount * $rate) + intdiv($divisor, 2), $divisor);
    }

    private function configuredAmount(Shop $shop, string $key, string $default): string
    {
        $setting = ShopSetting::query()
            ->where('shop_id', $shop->getKey())
            ->where('key', $key)
            ->first();
        $value = $setting?->typedValue() ?? $default;

        if (! is_string($value) && ! is_int($value)) {
            throw ValidationException::withMessages([
                'pricing' => ['A configured checkout amount is invalid.'],
            ]);
        }

        return (string) $value;
    }

    private function checkoutEnabled(Shop $shop): bool
    {
        $setting = ShopSetting::query()
            ->where('shop_id', $shop->getKey())
            ->where('key', 'checkout.enabled')
            ->first();

        return $setting?->typedValue() ?? true;
    }

    /**
     * @return list<array{code: string, label: string, requires_proof: bool, instructions: ?string, deposit_percentage?: string, pay_now_amount: string, cod_amount: string}>
     */
    private function paymentOptions(Shop $shop, ?int $orderTotalCents = null): array
    {
        $setting = ShopSetting::query()
            ->where('shop_id', $shop->getKey())
            ->where('key', 'checkout.payment_options')
            ->first();
        $options = $setting
            ? $setting->typedValue()
            : [['code' => 'cash_on_delivery', 'label' => 'Cash on delivery']];

        if (! is_array($options)) {
            throw ValidationException::withMessages([
                'payment_method' => ['The shop payment options are not configured correctly.'],
            ]);
        }

        $normalized = [];
        foreach ($options as $option) {
            if (! is_array($option)
                || ! is_string($option['code'] ?? null)
                || ! preg_match('/\A[a-z0-9_-]{1,40}\z/', $option['code'])
                || ! is_string($option['label'] ?? null)
                || trim($option['label']) === ''
                || (isset($option['requires_proof']) && ! is_bool($option['requires_proof']))
                || (isset($option['instructions']) && ! is_string($option['instructions']))
                || (isset($option['deposit_percentage'])
                    && (! is_string($option['deposit_percentage'])
                        && ! is_int($option['deposit_percentage'])
                        && ! is_float($option['deposit_percentage'])))
                || strlen((string) ($option['instructions'] ?? '')) > 2000) {
                throw ValidationException::withMessages([
                    'payment_method' => ['The shop payment options are not configured correctly.'],
                ]);
            }
            $normalizedOption = [
                'code' => $option['code'],
                'label' => $option['label'],
                'requires_proof' => $option['requires_proof'] ?? false,
                'instructions' => isset($option['instructions']) ? trim($option['instructions']) : null,
            ];
            if ($option['code'] === 'deposit_cod') {
                $percentage = (string) ($option['deposit_percentage'] ?? '');
                if (! preg_match('/\A(?:[1-9]\d?|100)(?:\.\d{1,2})?\z/', $percentage)) {
                    throw ValidationException::withMessages([
                        'payment_method' => ['The deposit percentage is not configured correctly.'],
                    ]);
                }
                $normalizedOption['deposit_percentage'] = $percentage;
            }

            if ($orderTotalCents !== null) {
                $depositAmountCents = $option['code'] === 'deposit_cod'
                    ? $this->depositAmountCents($orderTotalCents, $normalizedOption['deposit_percentage'])
                    : $orderTotalCents;
                $normalizedOption['pay_now_amount'] = $option['code'] === 'cash_on_delivery'
                    ? '0.00'
                    : CartMoney::fromCents($depositAmountCents);
                $normalizedOption['cod_amount'] = CartMoney::fromCents(
                    $option['code'] === 'cash_on_delivery' ? $orderTotalCents : $orderTotalCents - $depositAmountCents,
                );
            }
            $normalized[] = $normalizedOption;
        }

        return $normalized;
    }

    private function depositAmountCents(int $totalCents, string $percentage): int
    {
        [$whole, $fraction] = array_pad(explode('.', $percentage, 2), 2, '');
        $basisPoints = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        $depositCents = (intdiv($totalCents, 10000) * $basisPoints)
            + intdiv((($totalCents % 10000) * $basisPoints) + 5000, 10000);

        return min($totalCents, max(1, $depositCents));
    }

    /**
     * @return array<string, string|null>
     */
    private function addressSnapshot(CustomerAddress $address): array
    {
        return [
            'recipient_name' => $address->recipient_name,
            'phone' => $address->phone,
            'address_line_1' => $address->address_line_1,
            'address_line_2' => $address->address_line_2,
            'city' => $address->city,
            'township' => $address->township,
            'state' => $address->state,
            'postal_code' => $address->postal_code,
            'country' => $address->country,
        ];
    }

    private function newOrderNumber(Shop $shop): string
    {
        do {
            $number = 'MB-'.now()->format('Ymd').'-'.Str::upper(Str::random(8));
        } while (Order::query()
            ->where('shop_id', $shop->getKey())
            ->where('order_number', $number)
            ->exists());

        return $number;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function requestHash(array $attributes): string
    {
        $payload = [
            'customer_address_id' => (int) $attributes['customer_address_id'],
            'payment_method' => $attributes['payment_method'],
            'discount_code' => isset($attributes['discount_code'])
                ? mb_strtoupper(trim((string) $attributes['discount_code']))
                : null,
            'customer_note' => $attributes['customer_note'] ?? null,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{order: Order, pricing: array<string, string>, payment_options: list<array{code: string, label: string, requires_proof: bool, instructions: ?string, deposit_percentage?: string, pay_now_amount: string, cod_amount: string}>}
     */
    private function replayOrReject(CheckoutIdempotency $idempotency, string $requestHash): array
    {
        if (! hash_equals($idempotency->request_hash, $requestHash)) {
            abort(409, 'The idempotency key was already used with a different checkout request.');
        }

        if (! $idempotency->order_id) {
            abort(409, 'The checkout request is still being processed.');
        }

        $order = Order::query()
            ->forShop((int) $idempotency->shop_id)
            ->with('items')
            ->findOrFail($idempotency->order_id);

        return [
            'order' => $order,
            'pricing' => $this->pricing($order),
            'payment_options' => $this->paymentOptions($order->shop, CartMoney::toCents((string) $order->total)),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function pricing(Order $order): array
    {
        return [
            'currency' => $order->currency,
            'subtotal' => (string) $order->subtotal,
            'discount' => (string) $order->discount_total,
            'shipping_fee' => (string) $order->shipping_fee,
            'tax' => (string) $order->tax_total,
            'grand_total' => (string) $order->total,
        ];
    }
}
