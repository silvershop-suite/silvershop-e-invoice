<?php

namespace SilverShop\EInvoice\Build;

/**
 * Finds an IBAN (and a BIC, when it is there) in a free text such as "NL91 ABNA 0417 1643 00 t.n.v. Voorbeeld B.V." or
 * "IBAN DE89 3704 0044 0532 0130 00, BIC COBADEFFXXX". The IBAN must pass its check (ISO 13616, mod 97).
 */
final class BankAccount
{
    /**
     * Countries of the SEPA scheme: a transfer in euro to one of their IBANs is a SEPA credit transfer (UNCL4461 code 58).
     */
    public const SEPA = [
        'AD', 'AT', 'BE', 'BG', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GB', 'GI', 'GR', 'HR', 'HU', 'IE', 'IS',
        'IT', 'LI', 'LT', 'LU', 'LV', 'MC', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'SM', 'VA',
    ];

    /**
     * @return ?array{iban: string, bic: ?string}
     */
    public static function find(?string $text): ?array
    {
        $text = strtoupper((string) $text);
        if (!preg_match_all('/\b([A-Z]{2}[0-9]{2}(?:\s?[A-Z0-9]){11,30})\b/', $text, $matches)) {
            return null;
        }
        foreach ($matches[1] as $candidate) {
            $iban = (string) preg_replace('/\s+/', '', $candidate);
            // Try shorter: free text after the IBAN can stick to it ("…1643 00 T.N.V." does not, but digits can).
            for ($length = strlen($iban); $length >= 15; $length--) {
                $each = substr($iban, 0, $length);
                if (self::isValid($each)) {
                    return ['iban' => $each, 'bic' => self::bic($text)];
                }
            }
        }

        return null;
    }

    public static function isValid(string $iban): bool
    {
        if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }
        $moved = substr($iban, 4) . substr($iban, 0, 4);
        $digits = '';
        foreach (str_split($moved) as $char) {
            $digits .= ctype_alpha($char) ? (string) (ord($char) - 55) : $char;
        }
        $rest = 0;
        foreach (str_split($digits, 7) as $chunk) {
            $rest = (int) ($rest . $chunk) % 97;
        }

        return $rest === 1;
    }

    private static function bic(string $text): ?string
    {
        return preg_match('/\b(?:BIC|SWIFT)\s*:?\s*([A-Z]{4}[A-Z]{2}[A-Z0-9]{2}(?:[A-Z0-9]{3})?)\b/', $text, $match) ? $match[1] : null;
    }
}
