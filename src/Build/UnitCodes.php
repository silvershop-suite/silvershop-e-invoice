<?php

namespace SilverShop\EInvoice\Build;

use SilverStripe\Core\Config\Configurable;

/**
 * The unit of a quantity as a code of UN/ECE recommendation 20 (BT-130). A line of silvershop-suite/decimal-quantity says its
 * unit in its quantity text ("2.5 kg"); the unit is looked up in `units`. Everything else is a piece: C62 ("one").
 */
final class UnitCodes
{
    use Configurable;

    private static string $default_code = 'C62';

    /**
     * @var array<string, string> unit as printed (lower case) => code
     */
    private static array $units = [];

    public static function of(?string $quantityText): string
    {
        $default = (string) self::config()->get('default_code') ?: 'C62';
        $text = trim((string) $quantityText);
        if ($text === '' || !preg_match('/([^\d\s.,×x]+)\s*$/u', $text, $match)) {
            return $default;
        }
        $units = array_change_key_case((array) self::config()->get('units'), CASE_LOWER);

        return (string) ($units[mb_strtolower($match[1])] ?? $default);
    }
}
