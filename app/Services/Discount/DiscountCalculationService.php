<?php

namespace App\Services\Discount;

use App\Models\Discount;
use App\Models\Order;
use App\Models\PosSale;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Support\CartMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DiscountCalculationService
{
    /**
     * @param  list<array{product: Product, subtotal_cents: int}>  $lines
     * @return array{model: Discount|null, amount_cents: int, line_discount_cents: list<int>}
     */
    public function calculate(
        Shop $shop,
        ?ShopCustomer $customer,
        ?string $code,
        int $subtotalCents,
        array $lines,
    ): array {
        if ($code === null || trim($code) === '') {
            return [
                'model' => null,
                'amount_cents' => 0,
                'line_discount_cents' => array_fill(0, count($lines), 0),
            ];
        }

        $discount = Discount::query()
            ->where('shop_id', $shop->getKey())
            ->whereRaw('UPPER(code) = ?', [mb_strtoupper(trim($code))])
            ->lockForUpdate()
            ->first();

        $minimumAmount = $discount?->minimum_order_amount ?? $discount?->minimum_subtotal ?? '0.00';
        $startsAt = $discount?->start_at ?? $discount?->starts_at;
        $endsAt = $discount?->end_at ?? $discount?->ends_at;
        $customerLimit = $discount?->customer_limit ?? $discount?->per_customer_limit;

        if (! $discount
            || $discount->status !== 'active'
            || ($startsAt && $startsAt->isFuture())
            || ($endsAt && $endsAt->isPast())
            || $subtotalCents < CartMoney::toCents((string) $minimumAmount)
            || ($discount->usage_limit !== null && $discount->usage_count >= $discount->usage_limit)) {
            throw ValidationException::withMessages([
                'discount_code' => ['This coupon is invalid, expired, not yet active, or no longer eligible.'],
            ]);
        }

        $customerRestriction = DB::table('discount_customers')
            ->where('shop_id', $shop->getKey())
            ->where('discount_id', $discount->getKey());
        if ($customerRestriction->exists()
            && (! $customer || ! $customerRestriction->where('customer_id', $customer->customer_id)->exists())) {
            throw ValidationException::withMessages([
                'discount_code' => ['This coupon is not available to this customer.'],
            ]);
        }

        if ($customerLimit !== null && $customer !== null) {
            $orderUses = Order::query()
                ->where('shop_id', $shop->getKey())
                ->where('shop_customer_id', $customer->getKey())
                ->where('discount_id', $discount->getKey())
                ->count();
            $saleUses = PosSale::query()
                ->where('shop_id', $shop->getKey())
                ->where('shop_customer_id', $customer->getKey())
                ->where('discount_code', $discount->code)
                ->count();
            if ($orderUses + $saleUses >= $customerLimit) {
                throw ValidationException::withMessages([
                    'discount_code' => ['This coupon has reached its usage limit for this customer.'],
                ]);
            }
        }

        $eligibleIndexes = $this->eligibleLineIndexes($discount, $shop, $lines);
        $eligibleSubtotal = array_sum(array_map(
            static fn (int $index): int => $lines[$index]['subtotal_cents'],
            $eligibleIndexes,
        ));
        if ($eligibleSubtotal <= 0) {
            throw ValidationException::withMessages([
                'discount_code' => ['This coupon does not apply to the items in this order.'],
            ]);
        }

        $value = CartMoney::toCents((string) $discount->value);
        if ($discount->type === 'fixed') {
            $amount = min($eligibleSubtotal, $value);
        } elseif ($discount->type === 'percentage' && $value <= 10000) {
            if ($value !== 0 && $eligibleSubtotal > intdiv(PHP_INT_MAX - 5000, $value)) {
                throw ValidationException::withMessages([
                    'discount_code' => ['The calculated discount exceeds the supported amount.'],
                ]);
            }
            $amount = intdiv(($eligibleSubtotal * $value) + 5000, 10000);
        } else {
            throw ValidationException::withMessages([
                'discount_code' => ['The configured coupon is invalid.'],
            ]);
        }

        $maximumDiscount = $discount->maximum_discount_amount ?? $discount->maximum_discount;
        if ($maximumDiscount !== null) {
            $amount = min($amount, CartMoney::toCents((string) $maximumDiscount));
        }

        return [
            'model' => $discount,
            'amount_cents' => $amount,
            'line_discount_cents' => $this->allocate($lines, $eligibleIndexes, $amount),
        ];
    }

    /**
     * @param  list<array{product: Product, subtotal_cents: int}>  $lines
     * @return list<int>
     */
    private function eligibleLineIndexes(Discount $discount, Shop $shop, array $lines): array
    {
        $productIds = DB::table('discount_products')
            ->where('shop_id', $shop->getKey())
            ->where('discount_id', $discount->getKey())
            ->pluck('product_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $categoryIds = DB::table('discount_categories')
            ->where('shop_id', $shop->getKey())
            ->where('discount_id', $discount->getKey())
            ->pluck('category_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($productIds === [] && $categoryIds === []) {
            return array_keys($lines);
        }

        $indexes = [];
        foreach ($lines as $index => $line) {
            if (in_array((int) $line['product']->getKey(), $productIds, true)
                || in_array((int) $line['product']->category_id, $categoryIds, true)) {
                $indexes[] = $index;
            }
        }

        return $indexes;
    }

    /**
     * @param  list<array{product: Product, subtotal_cents: int}>  $lines
     * @param  list<int>  $eligibleIndexes
     * @return list<int>
     */
    private function allocate(array $lines, array $eligibleIndexes, int $amount): array
    {
        $result = array_fill(0, count($lines), 0);
        $remaining = $amount;
        foreach ($eligibleIndexes as $index) {
            $allocation = min($lines[$index]['subtotal_cents'], $remaining);
            $result[$index] = $allocation;
            $remaining -= $allocation;
        }
        if ($remaining !== 0) {
            throw ValidationException::withMessages([
                'discount_code' => ['The coupon amount exceeds the eligible subtotal.'],
            ]);
        }

        return $result;
    }
}
