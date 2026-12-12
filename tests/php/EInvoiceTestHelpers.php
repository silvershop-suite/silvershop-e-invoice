<?php

namespace SilverShop\EInvoice\Tests;

use DOMDocument;
use DOMXPath;
use SilverShop\EInvoice\Build\EInvoiceBuilder;
use SilverShop\EInvoice\Model\AllowanceCharge;
use SilverShop\EInvoice\Model\EInvoice;
use SilverShop\EInvoice\Model\Line;
use SilverShop\Invoicing\Amount;
use SilverShop\Invoicing\DocumentVat;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\Tests\LegalTestHelpers;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\i18n\i18n;
use SilverStripe\ORM\DB;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Shops in several countries and orders of their customers, built on the test helpers of silvershop-suite/invoicing (its orders,
 * payments and Dutch shop), and the calculation rules of EN 16931 checked in PHP.
 */
trait EInvoiceTestHelpers
{
    use LegalTestHelpers;

    private static array $noCompanyDetails = ['LegalForm' => '', 'RegisteredOffice' => '', 'RegisterCourt' => '', 'Directors' => '',
        'ShareCapital' => '', 'BankAccount' => ''];

    private function language(string $locale): void
    {
        i18n::config()->set('default_locale', $locale);
        i18n::set_locale($locale);
    }

    private function euros(): void
    {
        Config::modify()->set(ShopCurrency::class, 'currency_symbol', '€ ');
    }

    /**
     * A shop with its details. With silvershop-suite/store-profile they are in its fields, else in those of invoicing.
     *
     * @param array<string, mixed> $more
     */
    private function seller(
        string $country,
        string $name,
        string $vat,
        string $registration,
        string $street,
        string $postcode,
        string $city,
        array $more = []
    ): void {
        $hasProfile = SiteConfig::singleton()->hasField('StoreCountryCode');
        $this->shop($more + ($hasProfile ? self::$noCompanyDetails + ['TaxNumber' => ''] : []) + [
            'InvoiceTaxNumber' => '',
            'InvoiceLogoID' => 0,
            'InvoiceSellerCountry' => $country,
            'InvoiceSellerName' => $name,
            'InvoiceSellerAddress' => $street . "\n" . $postcode . ' ' . $city,
            'InvoiceVatNumber' => $vat,
            'InvoiceRegistrationNumber' => $registration,
            'InvoicePaymentDays' => 0,
            'InvoicePaymentText' => '',
        ] + ($hasProfile ? [
            'StoreCountryCode' => $country,
            'LegalName' => $name,
            'ShopName' => $name,
            'StoreStreet' => $street,
            'StorePostcode' => $postcode,
            'StoreCity' => $city,
            'VatNumber' => $vat,
            'RegistrationNumber' => $registration,
        ] : []));
        Config::modify()->set('SilverShop\\Extension\\ShopConfigExtension', 'base_currency', 'EUR');
        // The shipping costs of these tests follow the goods.
        Config::modify()->merge('SilverShop\\Invoicing\\CountryProfile', 'profiles', [
            'generic' => ['ancillary_modifiers' => ['SilverShop\\Invoicing\\Tests\\NamedTestModifier' => true]],
        ]);
    }

    /**
     * Koffie & Co, a Dutch shop with its bank account.
     */
    private function dutchSeller(array $more = []): void
    {
        $this->seller('NL', 'Bonenbranderij Noord B.V.', 'NL859012345B01', '81234567', 'Havenstraat 12', '1011 AB', 'Amsterdam', $more + [
            'ShopName' => 'Koffie & Co',
            'BankAccount' => 'NL91 ABNA 0417 1643 00',
            'InvoicePaymentText' => 'NL91 ABNA 0417 1643 00 t.n.v. Bonenbranderij Noord B.V.',
            'ContactEmail' => 'info@koffie.example',
        ]);
    }

    private function belgianSeller(array $more = []): void
    {
        $this->seller('BE', 'Koffiebranderij Schelde BV', 'BE0123456749', '0123.456.749', 'Meir 50', '2000', 'Antwerpen', $more + [
            'BankAccount' => 'BE68 5390 0754 7034',
            'InvoicePaymentText' => 'BE68 5390 0754 7034',
            'LegalForm' => 'BV',
        ]);
    }

    /**
     * The order of a customer in the country, with a company and a VAT number (silvershop-suite/vat-compliance) for a business.
     */
    private function addressed(Order $order, string $country, string $company = '', string $vatNumber = '', string $sent = ''): Order
    {
        $people = [
            'NL' => ['Sanne', 'de Vries', 'Lindengracht', '14', '1015 KJ', 'Amsterdam', 'Noord-Holland'],
            'BE' => ['Pieter', 'Janssens', 'Groenplaats', '7', '2000', 'Antwerpen', 'Antwerpen'],
            'DE' => ['Jonas', 'Becker', 'Oranienstraße', '42', '10999', 'Berlin', 'Berlin'],
            'CH' => ['Lea', 'Keller', 'Bahnhofstrasse', '10', '8001', 'Zürich', 'Zürich'],
            'FR' => ['Camille', 'Martin', 'Rue Mercière', '18', '69002', 'Lyon', 'Rhône'],
        ][$country];
        $address = Address::create([
            'FirstName' => $people[0],
            'Surname' => $people[1],
            'Company' => $company,
            'Address' => $people[2] . ' ' . $people[3],
            'PostalCode' => $people[4],
            'City' => $people[5],
            'State' => $people[6],
            'Country' => $country,
        ]);
        if ($address->hasField('HouseNumber')) {
            $address->HouseNumber = $people[3];
            $address->Address = $people[2];
        }
        $address->write();
        DB::prepared_query(
            'UPDATE "SilverShop_Order" SET "ShippingAddressID" = ?, "BillingAddressID" = ?, "FirstName" = ?, "Surname" = ?, "Email" = ? '
            . 'WHERE "ID" = ?',
            [$address->ID, $address->ID, $people[0], $people[1], strtolower($people[0]) . '@example.com', $order->ID]
        );
        if ($vatNumber !== '' && $order->hasField('VATNumber')) {
            DB::prepared_query(
                'UPDATE "SilverShop_Order" SET "VATNumber" = ?, "VATNumberStatus" = ?, "IsBusiness" = 1, '
                . '"VATNumberRequestIdentifier" = ?, "VATNumberCheckedAt" = ? WHERE "ID" = ?',
                [$vatNumber, 'valid', 'WAPIAAAAZD4kmcrL', '2026-12-09 14:02:00', $order->ID]
            );
        }
        if ($sent !== '') {
            DB::prepared_query('UPDATE "SilverShop_Order" SET "Dispatched" = ? WHERE "ID" = ?', [$sent, $order->ID]);
        }

        return $this->reload($order);
    }

    private function einvoice(ShopInvoice|ShopCreditMemo $document): EInvoice
    {
        return Injector::inst()->get(EInvoiceBuilder::class)->build($document);
    }

    /**
     * The calculation rules of EN 16931 (BR-CO-10 to BR-CO-17, BR-S-08, BR-x-08 per category), and the same VAT and total as
     * the VAT table of the document, to the cent.
     */
    private function assertRules(EInvoice $einvoice, ShopInvoice|ShopCreditMemo|null $document = null): void
    {
        $lineNet = array_sum(array_map(static fn (Line $line): int => $line->netAmount, $einvoice->lines));
        $allowances = 0;
        $charges = 0;
        foreach ($einvoice->allowanceCharges as $each) {
            $this->assertGreaterThan(0, $each->amount, 'An allowance or charge is above zero');
            $each->isCharge ? $charges += $each->amount : $allowances += $each->amount;
        }
        $totals = $einvoice->totals;
        $this->assertSame($lineNet, $totals->lineNet, 'BR-CO-10');
        $this->assertSame($allowances, $totals->allowances, 'BR-CO-11');
        $this->assertSame($charges, $totals->charges, 'BR-CO-12');
        $this->assertSame($lineNet - $allowances + $charges, $totals->taxExclusive, 'BR-CO-13');
        $tax = 0;
        foreach ($einvoice->vat as $breakdown) {
            $tax += $breakdown->taxAmount;
            $base = 0;
            foreach ($einvoice->lines as $line) {
                $base += $line->category === $breakdown->category && $line->rate === $breakdown->rate ? $line->netAmount : 0;
            }
            foreach ($einvoice->allowanceCharges as $each) {
                if ($each->category === $breakdown->category && $each->rate === $breakdown->rate) {
                    $base += $each->isCharge ? $each->amount : -$each->amount;
                }
            }
            $this->assertSame($base, $breakdown->taxableAmount, 'BR-' . $breakdown->category . '-08 ' . $breakdown->rate);
            $exact = $breakdown->taxableAmount * (float) $breakdown->rate / 100;
            $this->assertLessThan(100, abs($breakdown->taxAmount - $exact), 'BR-CO-17 (within one unit)');
            if ($breakdown->category !== 'S') {
                $this->assertSame(0, $breakdown->taxAmount, 'No VAT in ' . $breakdown->category);
            }
        }
        $this->assertSame($tax, $totals->tax, 'BR-CO-14');
        $this->assertSame($totals->taxExclusive + $totals->tax, $totals->taxInclusive, 'BR-CO-15');
        $this->assertSame($totals->taxInclusive - $totals->prepaid + $totals->rounding, $totals->payable, 'BR-CO-16');
        foreach ($einvoice->lines as $line) {
            $this->assertLessThanOrEqual(
                0.02,
                abs((float) $line->quantity * (float) $line->netPrice - $line->netAmount / 100),
                'PEPPOL-EN16931-R120 line ' . $line->id
            );
        }
        if ($document) {
            $this->assertSame(0, $totals->rounding, 'No rounding difference');
            $this->assertSame(Amount::cents($document->Total), $totals->taxInclusive, 'The total of the document');
            $vat = 0;
            foreach (DocumentVat::table($document->Lines()->toArray(), $document->isReverseCharged()) as [, $each]) {
                $vat += Amount::cents($each);
            }
            $this->assertSame($vat, $totals->tax, 'The VAT of the document');
        }
    }

    /**
     * The breakdown as "category rate" => [taxable, VAT], in euros.
     *
     * @return array<string, array{string, string}>
     */
    private function breakdownOf(EInvoice $einvoice): array
    {
        $rows = [];
        foreach ($einvoice->vat as $each) {
            $rows[$each->category . ' ' . $each->rate] = [$einvoice->money($each->taxableAmount), $einvoice->money($each->taxAmount)];
        }

        return $rows;
    }

    /**
     * @return list<string> "allowance S 21: 4.13 Discount"
     */
    private function allowanceChargesOf(EInvoice $einvoice): array
    {
        return array_map(static fn (AllowanceCharge $each): string => sprintf(
            '%s %s %s: %s %s',
            $each->isCharge ? 'charge' : 'allowance',
            $each->category,
            $each->rate,
            $einvoice->money($each->amount),
            $each->reason
        ), $einvoice->allowanceCharges);
    }

    private function xpath(string $xml): DOMXPath
    {
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'Well-formed XML');
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $xpath->registerNamespace('inv', 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
        $xpath->registerNamespace('cn', 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2');

        return $xpath;
    }

    private function value(DOMXPath $xpath, string $query): string
    {
        $nodes = $xpath->query($query);

        return $nodes && $nodes->length ? trim((string) $nodes->item(0)->textContent) : '';
    }
}
