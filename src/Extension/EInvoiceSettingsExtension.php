<?php

namespace SilverShop\EInvoice\Extension;

use SilverShop\EInvoice\Build\Identifiers;
use SilverShop\EInvoice\EInvoiceService;
use SilverShop\EInvoice\Model\Identifier;
use SilverShop\Invoicing\CountryProfile;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\TextField;

/**
 * Settings → Shop → E-invoice.
 *
 * @property string $EInvoiceSyntax
 * @property string $EInvoicePeppolId
 * @property string $EInvoiceContact
 * @property bool $EInvoiceEmbedPdf
 * @property bool $EInvoiceAttachToEmail
 * @extends Extension<\SilverStripe\SiteConfig\SiteConfig>
 */
class EInvoiceSettingsExtension extends Extension
{
    private static array $db = [
        // Empty: EInvoiceService.default_syntax (Peppol BIS Billing 3.0).
        'EInvoiceSyntax' => 'Varchar(40)',
        // The shop's electronic address, "0208:0123456749". Empty: from its VAT or registration number.
        'EInvoicePeppolId' => 'Varchar(100)',
        // The seller's contact point (BT-41), such as "Accounts". Empty: the shop's name.
        'EInvoiceContact' => 'Varchar(100)',
        'EInvoiceEmbedPdf' => 'Boolean(1)',
        'EInvoiceAttachToEmail' => 'Boolean',
    ];

    private static array $defaults = [
        'EInvoiceEmbedPdf' => true,
    ];

    protected function updateCMSFields(FieldList $fields): void
    {
        $owner = $this->getOwner();
        $tab = $fields->fieldByName('Root.Shop') ? 'Root.Shop.ShopTabs.EInvoice' : 'Root.EInvoice';
        $service = EInvoiceService::singleton();
        $syntaxes = $service->syntaxes();
        $default = $syntaxes[(string) $service->config()->get('default_syntax')] ?? '';
        $derived = $this->derivedPeppolId();

        $fields->addFieldsToTab($tab, [
            LiteralField::create('EInvoiceIntro', '<p class="message notice">' . Convert::raw2xml(_t(
                self::class . '.INTRO',
                'An e-invoice is the invoice or credit memo as structured data (XML) that bookkeeping software can read. It is '
                . 'made of every issued document; download it on the document, or export a period under Invoices.'
            )) . '</p>'),
            DropdownField::create('EInvoiceSyntax', _t(self::class . '.SYNTAX', 'Format'), $syntaxes)
                ->setEmptyString(_t(self::class . '.SYNTAX_DEFAULT', 'Default: {syntax}', ['syntax' => $default]))
                ->setDescription(_t(
                    self::class . '.SYNTAX_DESC',
                    'Peppol BIS Billing 3.0 suits most bookkeeping software and is the format of the Peppol network. NLCIUS '
                    . '(SI-UBL 2.0) is the Dutch variant. A document keeps the file it was given first.'
                )),
            TextField::create('EInvoicePeppolId', _t(self::class . '.PEPPOL_ID', 'Electronic address (Peppol ID)'))
                ->setAttribute('placeholder', $derived)
                ->setDescription(_t(
                    self::class . '.PEPPOL_ID_DESC',
                    'Where the shop receives e-invoices, as scheme:number, such as 0208:0123456749 (Belgian enterprise number) '
                    . 'or 0106:12345678 (KVK). Empty: {derived}.',
                    ['derived' => $derived !== '' ? $derived : _t(self::class . '.PEPPOL_ID_NONE', 'none, fill in the VAT number')]
                )),
            TextField::create('EInvoiceContact', _t(self::class . '.CONTACT', 'Contact for invoices'))
                ->setDescription(_t(
                    self::class . '.CONTACT_DESC',
                    'A name or a department, such as "Accounts", with the email address and phone number of the store profile. '
                    . 'Empty: the name of the shop. German business customers need all three.'
                )),
            CheckboxField::create('EInvoiceEmbedPdf', _t(self::class . '.EMBED_PDF', 'Put the PDF in the e-invoice'))
                ->setDescription(_t(
                    self::class . '.EMBED_PDF_DESC',
                    'Bookkeeping software shows it next to the data. It makes the file bigger.'
                )),
            CheckboxField::create('EInvoiceAttachToEmail', _t(
                self::class . '.ATTACH',
                'Attach the e-invoice (XML) to the email of an invoice or credit memo to a business'
            ))->setDescription(_t(
                self::class . '.ATTACH_DESC',
                'Next to the PDF, for customers with a company name or VAT number. Consumers only get the PDF.'
            )),
        ]);
        $fields->findOrMakeTab($tab)->setTitle(_t(self::class . '.TAB', 'E-invoice'));

        if ($owner->EInvoicePeppolId !== '' && $owner->EInvoicePeppolId !== null && !Identifier::parse($owner->EInvoicePeppolId)) {
            $fields->addFieldToTab($tab, LiteralField::create('EInvoicePeppolIdBad', '<p class="message bad">' . Convert::raw2xml(_t(
                self::class . '.PEPPOL_ID_BAD',
                'The electronic address is not scheme:number, such as 0208:0123456749. It is not used.'
            )) . '</p>'), 'EInvoicePeppolId');
        }
    }

    /**
     * The shop's Peppol ID from its VAT or registration number, as the e-invoice has it when the field is empty.
     */
    private function derivedPeppolId(): string
    {
        $owner = $this->getOwner();
        $country = (string) CountryProfile::sellerCountry();
        $endpoint = Identifiers::endpoint(
            $country,
            (string) $owner->InvoiceRegistrationNumberOrDefault(),
            Identifiers::vat((string) $owner->InvoiceVatNumberOrDefault())
        );

        return $endpoint ? $endpoint->participant() : '';
    }
}
