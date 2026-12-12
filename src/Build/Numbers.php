<?php

namespace SilverShop\EInvoice\Build;

/**
 * Decimals as an e-invoice writes them: a dot, no thousands separator.
 */
final class Numbers
{
    /**
     * A VAT rate (0.21) as a percentage: "21", "5.5", "0".
     */
    public static function percent(float $rate): string
    {
        return self::trim(number_format($rate * 100, 4, '.', ''), 0);
    }

    /**
     * A quantity: "2", "1.375".
     */
    public static function quantity(float $quantity): string
    {
        return self::trim(number_format($quantity, 4, '.', ''), 0);
    }

    /**
     * A unit price: at least two decimals, at most four ("12.95", "8.2645").
     */
    public static function price(float $price, int $max = 4): string
    {
        return self::trim(number_format($price, $max, '.', ''), 2);
    }

    /**
     * Without the zeros at the end, keeping at least $min decimals.
     */
    private static function trim(string $number, int $min): string
    {
        if (!str_contains($number, '.')) {
            return $number;
        }
        [$whole, $decimals] = explode('.', $number);
        $decimals = rtrim($decimals, '0');
        $decimals = str_pad($decimals, $min, '0');
        $result = $decimals === '' ? $whole : $whole . '.' . $decimals;

        return $result === '-0' ? '0' : $result;
    }
}
