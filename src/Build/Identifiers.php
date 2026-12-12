<?php

namespace SilverShop\EInvoice\Build;

use SilverShop\EInvoice\Model\Identifier;
use SilverStripe\Core\Config\Configurable;

/**
 * The electronic address (Peppol participant identifier, BT-34 and BT-49) and the legal registration identifier (BT-30, BT-47)
 * of a business, from its registration number and VAT number. The rules per country are data, see `_config/einvoice.yml`: a
 * country that has none uses its VAT number with the VAT scheme of the Peppol EAS code list.
 *
 * A rule is `{ scheme, from, pattern?, take?, pad? }`:
 * - from: `registration` (the number as it is), `registration_digits`, `vat` (with its country prefix, no spaces) or
 *   `vat_digits` (only the digits);
 * - take: only the first n characters (a French SIREN from a SIRET);
 * - pad: zeros in front up to n characters (an old Belgian VAT number of nine digits);
 * - pattern: a regular expression the value must match, else the next rule is tried.
 */
final class Identifiers
{
    use Configurable;

    /**
     * @var array<string, list<array<string, mixed>>> country => rules for the electronic address, before the VAT number
     */
    private static array $endpoint_rules = [];

    /**
     * @var array<string, string> country => the EAS scheme of its VAT numbers
     */
    private static array $vat_schemes = [];

    /**
     * @var array<string, list<array<string, mixed>>> country => rules for the legal registration identifier. Without a rule
     *     that matches, the registration number as it is, without a scheme.
     */
    private static array $legal_rules = [];

    public static function endpoint(string $country, string $registration, string $vat): ?Identifier
    {
        $country = self::country($country);
        $rules = (array) (self::config()->get('endpoint_rules')[$country] ?? []);
        $found = self::firstMatch($rules, $registration, $vat);
        if ($found) {
            return $found;
        }
        $vat = self::vat($vat);
        $vatCountry = self::country(substr($vat, 0, 2));
        $scheme = (string) (self::config()->get('vat_schemes')[$vatCountry] ?? '');

        return $vat !== '' && $scheme !== '' ? new Identifier($vat, $scheme) : null;
    }

    public static function legal(string $country, string $registration, string $vat): ?Identifier
    {
        $rules = (array) (self::config()->get('legal_rules')[self::country($country)] ?? []);
        $found = self::firstMatch($rules, $registration, $vat);
        if ($found) {
            return $found;
        }
        $registration = trim($registration);

        return $registration !== '' ? new Identifier($registration) : null;
    }

    /**
     * A VAT number without spaces, dots and dashes, in capitals: "nl 8590.12.345 b01" → "NL859012345B01".
     */
    public static function vat(?string $vat): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $vat));
    }

    /**
     * The country of a VAT prefix or an ISO code: Greece is EL in VAT numbers and GR elsewhere.
     */
    public static function country(?string $code): string
    {
        $code = strtoupper(trim((string) $code));

        return $code === 'EL' ? 'GR' : $code;
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private static function firstMatch(array $rules, string $registration, string $vat): ?Identifier
    {
        foreach ($rules as $rule) {
            $from = (string) ($rule['from'] ?? '');
            $value = match ($from) {
                'registration' => trim($registration),
                'registration_digits' => (string) preg_replace('/\D/', '', $registration),
                'vat' => self::vat($vat),
                'vat_digits' => (string) preg_replace('/\D/', '', self::vat($vat) !== '' ? substr(self::vat($vat), 2) : ''),
                default => '',
            };
            if ($value === '') {
                continue;
            }
            if (isset($rule['take'])) {
                $value = substr($value, 0, (int) $rule['take']);
            }
            if (isset($rule['pad'])) {
                $value = str_pad($value, (int) $rule['pad'], '0', STR_PAD_LEFT);
            }
            $pattern = (string) ($rule['pattern'] ?? '');
            if ($pattern !== '' && !preg_match('/' . str_replace('/', '\\/', $pattern) . '/', $value)) {
                continue;
            }

            return new Identifier($value, (string) $rule['scheme']);
        }

        return null;
    }
}
