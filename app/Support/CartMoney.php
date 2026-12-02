<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

final class CartMoney
{
    public static function lineTotal(string $unitPrice, string $quantity): string
    {
        $cents = self::toCents($unitPrice);
        $quantityUnits = InventoryQuantity::toUnits($quantity);

        if ($quantityUnits <= 0 || $cents < 0 || $cents > intdiv(PHP_INT_MAX - 500, $quantityUnits)) {
            throw ValidationException::withMessages([
                'quantity' => ['The cart line total exceeds the supported amount.'],
            ]);
        }

        return self::fromCents(intdiv(($cents * $quantityUnits) + 500, 1000));
    }

    /**
     * @param  iterable<string>  $amounts
     */
    public static function sum(iterable $amounts): string
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $cents = self::toCents($amount);
            if ($total > PHP_INT_MAX - $cents) {
                throw ValidationException::withMessages([
                    'cart' => ['The cart total exceeds the supported amount.'],
                ]);
            }
            $total += $cents;
        }

        return self::fromCents($total);
    }

    public static function toCents(string $amount): int
    {
        if (! preg_match('/^\d{1,15}(?:\.\d{1,2})?$/', $amount, $matches)) {
            throw ValidationException::withMessages([
                'price' => ['The stored price is invalid.'],
            ]);
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $whole = ltrim($whole, '0');
        if (strlen($whole) > 14) {
            throw ValidationException::withMessages([
                'price' => ['The stored price exceeds the supported amount.'],
            ]);
        }

        return ((int) ($whole === '' ? '0' : $whole) * 100)
            + (int) str_pad($fraction, 2, '0');
    }

    public static function fromCents(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
