<?php

namespace SilverShop\EInvoice\Check;

use SilverShop\EInvoice\Model\EInvoice;
use SilverStripe\Core\Config\Configurable;

/**
 * What staff should know about an e-invoice: details that are missing for the rules of EN 16931, Peppol BIS Billing 3.0 or the
 * syntax, with what to do. The XML is made anyway, from what the document has: bookkeeping software takes most of it.
 */
final class EInvoiceCheck
{
    use Configurable;

    /**
     * Countries whose rules ask for the seller's contact (name, phone number and email address) when the seller and the buyer
     * are both there: `country: true`. Germany (XRechnung, the German rules of Peppol: DE-R-002, DE-R-005 to DE-R-007).
     *
     * @var array<string, bool>
     */
    private static array $contact_countries = [];

    /**
     * Countries whose rules ask for the seller's legal registration identifier (BT-30) with one of these schemes: `country:
     * { scheme: true }`. The Netherlands: KVK or OIN (NLCIUS BR-NL-1, Peppol NL-R-003).
     *
     * @var array<string, array<string, bool>>
     */
    private static array $legal_id_schemes = [];

    /**
     * @return list<string>
     */
    public static function warnings(EInvoice $invoice, string $syntax = 'peppol-bis-3'): array
    {
        $warnings = [];
        $isPeppol = str_starts_with($syntax, 'peppol');
        if (!$invoice->seller->endpoint && $isPeppol) {
            $warnings[] = _t(
                self::class . '.SELLER_ENDPOINT',
                'The shop has no electronic address (Peppol ID), which Peppol needs. Fill it in under Settings → Shop → E-invoice, '
                . 'or fill in the VAT number or registration number of the shop.'
            );
        }
        if (!$invoice->buyer->endpoint && $isPeppol && $invoice->buyer->vatId) {
            $warnings[] = _t(
                self::class . '.BUYER_ENDPOINT',
                'No electronic address (Peppol ID) is known for the VAT number of the customer, so this e-invoice can\'t be sent '
                . 'through Peppol. Bookkeeping software can still read it.'
            );
        }
        if (!$invoice->seller->address || !$invoice->seller->address->isComplete()) {
            $warnings[] = _t(
                self::class . '.SELLER_ADDRESS',
                'The address of the shop is not complete in fields (street, postal code, city, country). Fill it in under '
                . 'Store profile.'
            );
        }
        if (!$invoice->buyer->address || $invoice->buyer->address->country === '') {
            $warnings[] = _t(self::class . '.BUYER_ADDRESS', 'The order has no address of the customer with a country.');
        }
        if (!$invoice->isCreditNote() && $invoice->totals->payable > 0 && !$invoice->paymentMeans) {
            $warnings[] = _t(
                self::class . '.NO_IBAN',
                'Something is still to be paid, but no IBAN of the shop was found. Fill in the bank account of the shop.'
            );
        }
        if ($invoice->totals->rounding !== 0) {
            $warnings[] = _t(
                self::class . '.ROUNDING',
                'The lines are {amount} off the total of the document. The e-invoice has it as a rounding amount.',
                ['amount' => $invoice->money($invoice->totals->rounding)]
            );
        }
        $country = $invoice->seller->country();
        $isContactRequired = !empty(((array) self::config()->get('contact_countries'))[$country])
            && $invoice->buyer->country() === $country;
        if ($isContactRequired && (!$invoice->seller->phone || !$invoice->seller->email)) {
            $warnings[] = _t(
                self::class . '.CONTACT',
                'Business customers in {country} need the phone number and email address of the shop on an e-invoice. Fill them in '
                . 'under Store profile.',
                ['country' => $country]
            );
        }
        $schemes = array_keys(array_filter((array) (((array) self::config()->get('legal_id_schemes'))[$country] ?? [])));
        $hasLegalId = $invoice->seller->legalId && in_array((string) $invoice->seller->legalId->scheme, array_map('strval', $schemes), true);
        if ($schemes && !$hasLegalId) {
            $warnings[] = _t(
                self::class . '.LEGAL_ID',
                'The rules of {country} ask for the registration number of the shop on an e-invoice. Fill it in, in the form of '
                . 'the country.',
                ['country' => $country]
            );
        }

        return $warnings;
    }
}
