<?php

namespace App\Support;

use InvalidArgumentException;

final class InventoryQuantity
{
    public static function toUnits(string|int|float $quantity): int
    {
        $quantity = (string) $quantity;
        if (! preg_match('/^(-?)(\d+)(?:\.(\d{1,3}))?$/', $quantity, $matches)) {
            throw new InvalidArgumentException('Inventory quantities must have at most three decimal places.');
        }

        $whole = ltrim($matches[2], '0');
        if (strlen($whole) > 12) {
            throw new InvalidArgumentException('Inventory quantities exceed the supported precision.');
        }

        $units = ((int) ($whole === '' ? '0' : $whole) * 1000)
            + (int) str_pad($matches[3] ?? '', 3, '0');

        return ($matches[1] ?? '') === '-' ? -$units : $units;
    }

    public static function fromUnits(int $units): string
    {
        $sign = $units < 0 ? '-' : '';
        $absolute = abs($units);

        return sprintf('%s%d.%03d', $sign, intdiv($absolute, 1000), $absolute % 1000);
    }
}
