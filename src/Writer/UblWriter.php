<?php

namespace SilverShop\EInvoice\Writer;

use SilverShop\EInvoice\Model\AllowanceCharge;
use SilverShop\EInvoice\Model\Attachment;
use SilverShop\EInvoice\Model\EInvoice;
use SilverShop\EInvoice\Model\Identifier;
use SilverShop\EInvoice\Model\Line;
use SilverShop\EInvoice\Model\Party;
use SilverShop\EInvoice\Model\PostalAddress;
use XMLWriter;

/**
 * Writes UBL 2.1 Invoice and CreditNote. The syntax's options say which specification it follows:
 *
 * - customization: BT-24, such as Peppol BIS Billing 3.0 or NLCIUS;
 * - profile: BT-23;
 * - omit: elements the specification doesn't want (NLCIUS: BR-NL-24 to BR-NL-35), as `name: true`:
 *   PrecedingInvoiceDate, SellerTaxRegistration, SellerLegalInfo, AddressLine, CountrySubentity, PaymentAccountName,
 *   PaymentBranch, AllowanceChargeReasonCode, ExemptionReasonCode.
 *
 * The elements follow the order of the UBL 2.1 schema. Empty elements are left out (PEPPOL-EN16931-R008).
 */
class UblWriter implements EInvoiceWriter
{
    private const CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    private const CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    private XMLWriter $xml;

    private EInvoice $invoice;

    /** @var array<string, bool> */
    private array $omit = [];

    public function write(EInvoice $invoice, array $options = [], ?Attachment $attachment = null): string
    {
        $this->invoice = $invoice;
        $this->omit = array_filter((array) ($options['omit'] ?? []));
        $isCredit = $invoice->isCreditNote();
        $root = $isCredit ? 'CreditNote' : 'Invoice';

        $this->xml = new XMLWriter();
        $this->xml->openMemory();
        $this->xml->setIndent(true);
        $this->xml->setIndentString('  ');
        $this->xml->startDocument('1.0', 'UTF-8');
        $this->xml->startElement($root);
        $this->xml->writeAttribute('xmlns', 'urn:oasis:names:specification:ubl:schema:xsd:' . $root . '-2');
        $this->xml->writeAttribute('xmlns:cac', self::CAC);
        $this->xml->writeAttribute('xmlns:cbc', self::CBC);

        $this->cbc('CustomizationID', (string) ($options['customization'] ?? ''));
        $this->cbc('ProfileID', (string) ($options['profile'] ?? ''));
        $this->cbc('ID', $invoice->number);
        $this->cbc('IssueDate', $invoice->issueDate);
        if (!$isCredit) {
            $this->cbc('DueDate', $invoice->dueDate);
            $this->cbc('InvoiceTypeCode', $invoice->typeCode);
        } else {
            $this->cbc('CreditNoteTypeCode', $invoice->typeCode);
        }
        $this->cbc('Note', implode("\n", $invoice->notes));
        $this->cbc('DocumentCurrencyCode', $invoice->currency);
        $this->cbc('BuyerReference', $invoice->buyerReference);
        if ($invoice->orderReference) {
            $this->xml->startElement('cac:OrderReference');
            $this->cbc('ID', $invoice->orderReference);
            $this->xml->endElement();
        }
        if ($invoice->precedingNumber) {
            $this->xml->startElement('cac:BillingReference');
            $this->xml->startElement('cac:InvoiceDocumentReference');
            $this->cbc('ID', $invoice->precedingNumber);
            if (!$this->omits('PrecedingInvoiceDate')) {
                $this->cbc('IssueDate', $invoice->precedingDate);
            }
            $this->xml->endElement();
            $this->xml->endElement();
        }
        if ($attachment) {
            $this->attachment($attachment);
        }
        $this->party('cac:AccountingSupplierParty', $invoice->seller, true);
        $this->party('cac:AccountingCustomerParty', $invoice->buyer, false);
        $this->delivery();
        $this->paymentMeans();
        if ($invoice->paymentTerms) {
            $this->xml->startElement('cac:PaymentTerms');
            $this->cbc('Note', $invoice->paymentTerms);
            $this->xml->endElement();
        }
        foreach ($invoice->allowanceCharges as $each) {
            $this->allowanceCharge($each);
        }
        $this->taxTotal();
        $this->monetaryTotal();
        foreach ($invoice->lines as $line) {
            $this->line($line, $isCredit);
        }

        $this->xml->endElement();
        $this->xml->endDocument();

        return $this->xml->outputMemory();
    }

    public function mimeType(): string
    {
        return 'application/xml';
    }

    public function extension(): string
    {
        return 'xml';
    }

    private function omits(string $name): bool
    {
        return !empty($this->omit[$name]);
    }

    /**
     * @param array<string, string> $attributes
     */
    private function cbc(string $name, ?string $value, array $attributes = []): void
    {
        $value = self::clean((string) $value);
        if (trim($value) === '') {
            return;
        }
        $this->xml->startElement('cbc:' . $name);
        foreach ($attributes as $attribute => $attributeValue) {
            if ($attributeValue !== '') {
                $this->xml->writeAttribute($attribute, $attributeValue);
            }
        }
        $this->xml->text($value);
        $this->xml->endElement();
    }

    private function amount(string $name, int $cents): void
    {
        $this->cbc($name, $this->invoice->money($cents), ['currencyID' => $this->invoice->currency]);
    }

    private function attachment(Attachment $attachment): void
    {
        $this->xml->startElement('cac:AdditionalDocumentReference');
        $this->cbc('ID', $attachment->id);
        $this->cbc('DocumentDescription', $attachment->description);
        $this->xml->startElement('cac:Attachment');
        $this->xml->startElement('cbc:EmbeddedDocumentBinaryObject');
        $this->xml->writeAttribute('mimeCode', $attachment->mimeType);
        $this->xml->writeAttribute('filename', self::clean($attachment->fileName));
        $this->xml->text(base64_encode($attachment->content));
        $this->xml->endElement();
        $this->xml->endElement();
        $this->xml->endElement();
    }

    private function party(string $element, Party $party, bool $isSeller): void
    {
        $this->xml->startElement($element);
        $this->xml->startElement('cac:Party');
        if ($party->endpoint) {
            $this->identifier('EndpointID', $party->endpoint);
        }
        if ($party->tradingName) {
            $this->xml->startElement('cac:PartyName');
            $this->cbc('Name', $party->tradingName);
            $this->xml->endElement();
        }
        if ($party->address) {
            $this->address('cac:PostalAddress', $party->address);
        }
        if ($party->vatId) {
            $this->taxScheme($party->vatId, 'VAT');
        }
        if ($isSeller && $party->taxRegistrationId && !$this->omits('SellerTaxRegistration')) {
            // BT-32: a scheme other than VAT; FC (fiscal code), as XRechnung does.
            $this->taxScheme($party->taxRegistrationId, 'FC');
        }
        $this->xml->startElement('cac:PartyLegalEntity');
        $this->cbc('RegistrationName', $party->name);
        if ($party->legalId) {
            $this->identifier('CompanyID', $party->legalId);
        }
        if ($isSeller && !$this->omits('SellerLegalInfo')) {
            $this->cbc('CompanyLegalForm', $party->legalInfo);
        }
        $this->xml->endElement();
        if ($party->contactName || $party->phone || $party->email) {
            $this->xml->startElement('cac:Contact');
            $this->cbc('Name', $party->contactName);
            $this->cbc('Telephone', $party->phone);
            $this->cbc('ElectronicMail', $party->email);
            $this->xml->endElement();
        }
        $this->xml->endElement();
        $this->xml->endElement();
    }

    private function identifier(string $name, Identifier $identifier): void
    {
        $this->cbc($name, $identifier->value, ['schemeID' => (string) $identifier->scheme]);
    }

    private function taxScheme(string $companyId, string $scheme): void
    {
        $this->xml->startElement('cac:PartyTaxScheme');
        $this->cbc('CompanyID', $companyId);
        $this->xml->startElement('cac:TaxScheme');
        $this->cbc('ID', $scheme);
        $this->xml->endElement();
        $this->xml->endElement();
    }

    private function address(string $element, PostalAddress $address): void
    {
        $this->xml->startElement($element);
        $this->cbc('StreetName', $address->street);
        $this->cbc('AdditionalStreetName', $address->additional);
        $this->cbc('CityName', $address->city);
        $this->cbc('PostalZone', $address->postalCode);
        if (!$this->omits('CountrySubentity')) {
            $this->cbc('CountrySubentity', $address->subdivision);
        }
        if ($address->line !== '' && !$this->omits('AddressLine')) {
            $this->xml->startElement('cac:AddressLine');
            $this->cbc('Line', $address->line);
            $this->xml->endElement();
        }
        if ($address->country !== '') {
            $this->xml->startElement('cac:Country');
            $this->cbc('IdentificationCode', $address->country);
            $this->xml->endElement();
        }
        $this->xml->endElement();
    }

    private function delivery(): void
    {
        $delivery = $this->invoice->delivery;
        if (!$delivery || (!$delivery->date && !$delivery->address)) {
            return;
        }
        $this->xml->startElement('cac:Delivery');
        $this->cbc('ActualDeliveryDate', $delivery->date);
        if ($delivery->address) {
            $this->xml->startElement('cac:DeliveryLocation');
            $this->address('cac:Address', $delivery->address);
            $this->xml->endElement();
        }
        if ($delivery->name) {
            $this->xml->startElement('cac:DeliveryParty');
            $this->xml->startElement('cac:PartyName');
            $this->cbc('Name', $delivery->name);
            $this->xml->endElement();
            $this->xml->endElement();
        }
        $this->xml->endElement();
    }

    private function paymentMeans(): void
    {
        $means = $this->invoice->paymentMeans;
        if (!$means) {
            return;
        }
        $this->xml->startElement('cac:PaymentMeans');
        $this->cbc('PaymentMeansCode', $means->code);
        $this->cbc('PaymentID', $means->paymentId);
        if ($means->iban) {
            $this->xml->startElement('cac:PayeeFinancialAccount');
            $this->cbc('ID', $means->iban);
            if (!$this->omits('PaymentAccountName')) {
                $this->cbc('Name', $means->accountName);
            }
            $isSepa = in_array($means->code, ['58', '59'], true);
            if ($means->bic && !($isSepa && $this->omits('PaymentBranch'))) {
                $this->xml->startElement('cac:FinancialInstitutionBranch');
                $this->cbc('ID', $means->bic);
                $this->xml->endElement();
            }
            $this->xml->endElement();
        }
        $this->xml->endElement();
    }

    private function allowanceCharge(AllowanceCharge $each): void
    {
        $this->xml->startElement('cac:AllowanceCharge');
        $this->cbc('ChargeIndicator', $each->isCharge ? 'true' : 'false');
        if (!$this->omits('AllowanceChargeReasonCode')) {
            $this->cbc('AllowanceChargeReasonCode', $each->reasonCode);
        }
        $this->cbc('AllowanceChargeReason', $each->reason);
        $this->amount('Amount', $each->amount);
        $this->taxCategory('cac:TaxCategory', $each->category, $each->rate);
        $this->xml->endElement();
    }

    private function taxCategory(string $element, string $category, string $rate, ?string $code = null, ?string $reason = null): void
    {
        $this->xml->startElement($element);
        $this->cbc('ID', $category);
        if ($category !== 'O') {
            // Not subject to VAT has no rate (BR-O-05); the others do, 0 when they have no VAT.
            $this->xml->startElement('cbc:Percent');
            $this->xml->text($rate);
            $this->xml->endElement();
        }
        if (!$this->omits('ExemptionReasonCode')) {
            $this->cbc('TaxExemptionReasonCode', $code);
        }
        $this->cbc('TaxExemptionReason', $reason);
        $this->xml->startElement('cac:TaxScheme');
        $this->cbc('ID', 'VAT');
        $this->xml->endElement();
        $this->xml->endElement();
    }

    private function taxTotal(): void
    {
        $this->xml->startElement('cac:TaxTotal');
        $this->amount('TaxAmount', $this->invoice->totals->tax);
        foreach ($this->invoice->vat as $breakdown) {
            $this->xml->startElement('cac:TaxSubtotal');
            $this->amount('TaxableAmount', $breakdown->taxableAmount);
            $this->amount('TaxAmount', $breakdown->taxAmount);
            $this->taxCategory('cac:TaxCategory', $breakdown->category, $breakdown->rate, $breakdown->exemptionCode, $breakdown->exemptionReason);
            $this->xml->endElement();
        }
        $this->xml->endElement();
    }

    private function monetaryTotal(): void
    {
        $totals = $this->invoice->totals;
        $hasAllowances = (bool) array_filter($this->invoice->allowanceCharges, static fn (AllowanceCharge $each): bool => !$each->isCharge);
        $hasCharges = (bool) array_filter($this->invoice->allowanceCharges, static fn (AllowanceCharge $each): bool => $each->isCharge);
        $this->xml->startElement('cac:LegalMonetaryTotal');
        $this->amount('LineExtensionAmount', $totals->lineNet);
        $this->amount('TaxExclusiveAmount', $totals->taxExclusive);
        $this->amount('TaxInclusiveAmount', $totals->taxInclusive);
        if ($hasAllowances) {
            $this->amount('AllowanceTotalAmount', $totals->allowances);
        }
        if ($hasCharges) {
            $this->amount('ChargeTotalAmount', $totals->charges);
        }
        if ($totals->prepaid !== 0) {
            $this->amount('PrepaidAmount', $totals->prepaid);
        }
        if ($totals->rounding !== 0) {
            $this->amount('PayableRoundingAmount', $totals->rounding);
        }
        $this->amount('PayableAmount', $totals->payable);
        $this->xml->endElement();
    }

    private function line(Line $line, bool $isCredit): void
    {
        $this->xml->startElement($isCredit ? 'cac:CreditNoteLine' : 'cac:InvoiceLine');
        $this->cbc('ID', $line->id);
        $this->cbc($isCredit ? 'CreditedQuantity' : 'InvoicedQuantity', $line->quantity, ['unitCode' => $line->unitCode]);
        $this->amount('LineExtensionAmount', $line->netAmount);
        $this->xml->startElement('cac:Item');
        $this->cbc('Description', $line->description);
        $this->cbc('Name', $line->name);
        if ($line->sellerItemId) {
            $this->xml->startElement('cac:SellersItemIdentification');
            $this->cbc('ID', $line->sellerItemId);
            $this->xml->endElement();
        }
        $this->taxCategory('cac:ClassifiedTaxCategory', $line->category, $line->rate);
        $this->xml->endElement();
        $this->xml->startElement('cac:Price');
        $this->cbc('PriceAmount', $line->netPrice, ['currencyID' => $this->invoice->currency]);
        $this->xml->endElement();
        $this->xml->endElement();
    }

    /**
     * Without the characters XML 1.0 doesn't allow.
     */
    private static function clean(string $text): string
    {
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
    }
}
