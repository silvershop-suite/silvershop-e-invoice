<?php

namespace SilverShop\EInvoice\Build;

use SilverShop\EInvoice\Model\Delivery;
use SilverShop\EInvoice\Model\Identifier;
use SilverShop\EInvoice\Model\Party;
use SilverShop\EInvoice\Model\PostalAddress;
use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverStripe\Control\Email\Email;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The seller, the buyer and the delivery of an e-invoice.
 *
 * The seller comes from the shop's settings: silvershop-suite/store-profile when it is installed (legal name, structured address,
 * VAT and registration numbers, bank account), else the settings of silvershop-suite/invoicing. The buyer comes from the order:
 * its billing address and the VAT number that the document recorded (silvershop-suite/vat-compliance).
 */
class PartyBuilder
{
    public function seller(ShopInvoice|ShopCreditMemo $document): Party
    {
        $config = SiteConfig::current_site_config();
        $country = (string) CountryProfile::sellerCountry();
        $frozenVat = $document->hasField('SellerVatNumber') ? (string) $document->getField('SellerVatNumber') : '';
        $vat = Identifiers::vat($frozenVat !== '' ? $frozenVat : (string) $config->InvoiceVatNumberOrDefault());
        $registration = (string) $config->InvoiceRegistrationNumberOrDefault();
        $endpoint = Identifier::parse((string) $config->getField('EInvoicePeppolId'))
            ?? Identifiers::endpoint($country, $registration, $vat);
        $taxNumber = trim((string) $config->InvoiceTaxNumberOrDefault());
        $details = trim((string) $config->InvoiceCompanyDetails());
        // The bank account of those details is in the payment instructions (BG-16), not in the legal information.
        $bank = $config->hasField('BankAccount') ? trim((string) $config->getField('BankAccount')) : '';
        if ($bank !== '') {
            $bankText = _t('SilverShop\\Invoicing\\Document.COMPANY_BANK', 'Bank account: {account}', ['account' => $bank]);
            $details = trim(str_replace([' · ' . $bankText, $bankText], '', $details), ' ·');
        }
        $email = $config->hasField('ContactEmail') ? trim((string) $config->getField('ContactEmail')) : '';
        $email = $email !== '' ? $email : trim((string) Email::config()->get('admin_email'));
        $phone = $config->hasField('ContactPhone') ? trim((string) $config->getField('ContactPhone')) : '';
        $name = trim((string) $config->InvoiceSellerNameOrDefault());
        $tradingName = trim((string) $config->InvoiceTradingName());
        // The contact point (BT-41): the shop's own, else its name.
        $contact = trim((string) $config->getField('EInvoiceContact'));
        $contact = $contact !== '' ? $contact : ($tradingName !== '' ? $tradingName : $name);

        return new Party(
            name: $name,
            tradingName: $tradingName !== '' ? $tradingName : null,
            address: $this->sellerAddress($config, $country),
            vatId: $vat !== '' ? $vat : null,
            taxRegistrationId: $taxNumber !== '' ? $taxNumber : null,
            legalId: Identifiers::legal($country, $registration, $vat),
            endpoint: $endpoint,
            legalInfo: $details !== '' ? $details : null,
            contactName: $phone !== '' || $email !== '' ? $contact : null,
            phone: $phone !== '' ? $phone : null,
            email: $email !== '' ? $email : null,
        );
    }

    public function buyer(ShopInvoice|ShopCreditMemo $document): Party
    {
        $order = $document->Order();
        $address = $this->billingAddress($order);
        $vat = Identifiers::vat((string) $document->BuyerVat());
        $company = $address ? trim((string) $address->Company) : '';
        $person = $address ? trim($address->FirstName . ' ' . $address->Surname) : '';
        if ($person === '' && $order->exists()) {
            $person = trim((string) $order->getName());
        }
        $vatCountry = Identifiers::country(substr($vat, 0, 2));
        $phone = $address ? trim((string) $address->Phone) : '';
        $email = $order->exists() ? trim((string) $order->getLatestEmail()) : '';

        return new Party(
            name: $company !== '' ? $company : ($person !== '' ? $person : $this->unknownBuyer()),
            address: $address ? $this->address($address) : null,
            vatId: $vat !== '' ? $vat : null,
            // The buyer's registration number isn't known; in Belgium it is the VAT number without BE.
            legalId: $vat !== '' ? $this->legalFromVat($vatCountry, $vat) : null,
            endpoint: $vat !== '' ? Identifiers::endpoint($vatCountry, '', $vat) : null,
            contactName: $company !== '' && $person !== '' ? $person : null,
            phone: $phone !== '' ? $phone : null,
            email: $email !== '' ? $email : null,
        );
    }

    /**
     * The shipping address, when the order has one.
     */
    public function delivery(ShopInvoice|ShopCreditMemo $document, ?string $date): ?Delivery
    {
        $order = $document->Order();
        $address = $order->exists() ? $order->ShippingAddress() : null;
        if (!$address || !$address->exists()) {
            return $date ? new Delivery($date) : null;
        }
        $name = trim((string) $address->Company) ?: trim($address->FirstName . ' ' . $address->Surname);

        return new Delivery($date, $name !== '' ? $name : null, $this->address($address));
    }

    public function address(Address $address): PostalAddress
    {
        $street = trim((string) $address->Address);
        $number = $address->hasField('HouseNumber') ? trim((string) $address->getField('HouseNumber')) : '';
        if ($number !== '' && !preg_match('/(^|\s)' . preg_quote($number, '/') . '$/u', $street)) {
            $street = trim($street . ' ' . $number);
        }

        return new PostalAddress(
            street: $street,
            additional: trim((string) $address->AddressLine2),
            city: trim((string) $address->City),
            postalCode: trim((string) $address->PostalCode),
            subdivision: trim((string) $address->State),
            country: Identifiers::country((string) $address->getField('Country')),
        );
    }

    private function billingAddress(Order $order): ?Address
    {
        if (!$order->exists()) {
            return null;
        }
        foreach ([$order->BillingAddress(), $order->ShippingAddress()] as $address) {
            if ($address && $address->exists()) {
                return $address;
            }
        }

        return null;
    }

    private function legalFromVat(string $country, string $vat): ?Identifier
    {
        $legal = Identifiers::legal($country, '', $vat);

        // Only a rule that reads the VAT number gives a legal identifier for a buyer; the VAT number itself is BT-48.
        return $legal && $legal->scheme !== null ? $legal : null;
    }

    private function unknownBuyer(): string
    {
        return _t(self::class . '.CUSTOMER', 'Customer');
    }

    private function sellerAddress(SiteConfig $config, string $country): ?PostalAddress
    {
        if ($config->hasMethod('hasStoreAddress') && $config->hasStoreAddress()) {
            return new PostalAddress(
                street: trim((string) $config->getField('StoreStreet')),
                additional: trim((string) $config->getField('StoreAddressLine2')),
                city: trim((string) $config->getField('StoreCity')),
                postalCode: trim((string) $config->getField('StorePostcode')),
                subdivision: trim((string) $config->getField('StoreRegion')),
                country: Identifiers::country((string) $config->getField('StoreCountryCode') ?: $country),
            );
        }

        return self::parseAddress((string) $config->InvoiceSellerAddress, $country);
    }

    /**
     * A free text address of invoicing's settings, as well as it goes: the first line is the street, a line that starts with a
     * postal code has the city. Use silvershop-suite/store-profile for an address in fields.
     */
    public static function parseAddress(string $text, string $country): ?PostalAddress
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: []), static fn (string $line): bool => $line !== ''));
        if (!$lines && $country === '') {
            return null;
        }
        $street = array_shift($lines) ?? '';
        $city = '';
        $postcode = '';
        $rest = [];
        foreach ($lines as $line) {
            if ($city === '' && preg_match('/^(?:[A-Z]{1,2}-)?([0-9]{4,5}(?:\s?[A-Z]{2})?|[A-Z0-9]{2,4}\s[0-9][A-Z]{2})[,\s]+(.+)$/u', $line, $match)) {
                $postcode = $match[1];
                $city = trim($match[2]);
                continue;
            }
            $rest[] = $line;
        }

        return new PostalAddress(
            street: $street,
            additional: (string) array_shift($rest),
            city: $city,
            postalCode: $postcode,
            country: Identifiers::country($country),
            line: implode(', ', $rest),
        );
    }
}
