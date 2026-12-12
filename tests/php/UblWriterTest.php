<?php

namespace SilverShop\EInvoice\Tests;

use SilverShop\EInvoice\EInvoiceService;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tests\ExclusiveTaxTestModifier;
use SilverShop\Invoicing\Tests\NamedTestModifier;
use SilverShop\Invoicing\Tests\RatedCostTestExtension;
use SilverShop\Invoicing\Tests\TestDetailedOrderItem;
use SilverStripe\Dev\SapphireTest;

/**
 * UBL 2.1 as Peppol BIS Billing 3.0 and NLCIUS: the elements in the order of the schema, the amounts, no empty elements, the
 * PDF inside. The full checks against the schema and the Schematron rules run outside the tests (journal/tools/agents/einvoice).
 */
class UblWriterTest extends SapphireTest
{
    use EInvoiceTestHelpers;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        ExclusiveTaxTestModifier::class,
        NamedTestModifier::class,
        TestDetailedOrderItem::class,
    ];

    protected static $required_extensions = [
        ShopInvoiceLine::class => [RatedCostTestExtension::class],
        ShopCreditMemoLine::class => [RatedCostTestExtension::class],
    ];

    /** The children of the root, in the order of the UBL 2.1 schema, of those this module writes. */
    private const INVOICE_ORDER = ['CustomizationID', 'ProfileID', 'ID', 'IssueDate', 'DueDate', 'InvoiceTypeCode', 'Note',
        'DocumentCurrencyCode', 'BuyerReference', 'OrderReference', 'BillingReference', 'AdditionalDocumentReference',
        'AccountingSupplierParty', 'AccountingCustomerParty', 'Delivery', 'PaymentMeans', 'PaymentTerms', 'AllowanceCharge',
        'TaxTotal', 'LegalMonetaryTotal', 'InvoiceLine'];

    public function testPeppolInvoice(): void
    {
        $this->dutchSeller(['EInvoiceEmbedPdf' => false, 'InvoicePaymentDays' => 14]);
        $order = $this->addressed($this->sale(['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]], ['Shipping' => 6.95]), 'NL', 'Bakkerij De Korrel B.V.');
        $invoice = InvoiceService::invoiceForOrder($order);
        $xml = EInvoiceService::singleton()->render($invoice);
        $xpath = $this->xpath($xml);

        $this->assertSame('urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', $xpath->document->documentElement->namespaceURI);
        $this->assertInOrder($xpath, self::INVOICE_ORDER);
        $this->assertSame('urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0', $this->value($xpath, '/inv:Invoice/cbc:CustomizationID'));
        $this->assertSame($invoice->Number, $this->value($xpath, '/inv:Invoice/cbc:ID'));
        $this->assertSame('380', $this->value($xpath, '/inv:Invoice/cbc:InvoiceTypeCode'));
        $this->assertSame('EUR', $this->value($xpath, '/inv:Invoice/cbc:DocumentCurrencyCode'));
        $this->assertSame('2026-12-24', $this->value($xpath, '/inv:Invoice/cbc:DueDate'));
        $this->assertSame('0106', $xpath->query('//cac:AccountingSupplierParty//cbc:EndpointID/@schemeID')->item(0)->nodeValue);
        $this->assertSame('81234567', $this->value($xpath, '//cac:AccountingSupplierParty//cbc:EndpointID'));
        $this->assertSame('Bakkerij De Korrel B.V.', $this->value($xpath, '//cac:AccountingCustomerParty//cbc:RegistrationName'));
        $this->assertSame('8.19', $this->value($xpath, '/inv:Invoice/cac:TaxTotal/cbc:TaxAmount'));
        $this->assertSame('EUR', $xpath->query('/inv:Invoice/cac:TaxTotal/cbc:TaxAmount/@currencyID')->item(0)->nodeValue);
        $this->assertSame(2, $xpath->query('//cac:TaxSubtotal')->length);
        $this->assertSame('61.95', $this->value($xpath, '//cac:LegalMonetaryTotal/cbc:PayableAmount'));
        $this->assertSame('6.03', $this->value($xpath, '//cac:LegalMonetaryTotal/cbc:ChargeTotalAmount'));
        $this->assertSame(0, $xpath->query('//cac:LegalMonetaryTotal/cbc:AllowanceTotalAmount')->length);
        $this->assertSame('NL91ABNA0417164300', $this->value($xpath, '//cac:PayeeFinancialAccount/cbc:ID'));
        $this->assertSame('C62', $xpath->query('//cbc:InvoicedQuantity/@unitCode')->item(0)->nodeValue);
        $this->assertSame(0, $xpath->query('//cac:AdditionalDocumentReference')->length);
        $this->assertSame(0, $xpath->query('//*[not(*) and not(normalize-space())]')->length, 'No empty elements');
    }

    public function testThePdfIsInside(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->addressed($this->mugs(), 'NL'));
        $xpath = $this->xpath(EInvoiceService::singleton()->render($invoice));

        $binary = $xpath->query('//cac:AdditionalDocumentReference/cac:Attachment/cbc:EmbeddedDocumentBinaryObject')->item(0);
        $this->assertNotNull($binary);
        $this->assertSame('application/pdf', $binary->getAttribute('mimeCode'));
        $this->assertSame($invoice->PdfFileName(), $binary->getAttribute('filename'));
        $this->assertSame($invoice->PdfData(), base64_decode($binary->textContent));
    }

    public function testCreditNote(): void
    {
        $this->dutchSeller(['EInvoiceEmbedPdf' => false]);
        $invoice = InvoiceService::invoiceForOrder($this->addressed($this->sale(['Mug' => [10, 3, 0.21]], ['Shipping' => 4.95]), 'NL'));
        $memo = CreditMemoService::creditMemoForInvoice($invoice);
        $xpath = $this->xpath(EInvoiceService::singleton()->render($memo));

        $this->assertSame('urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2', $xpath->document->documentElement->namespaceURI);
        $this->assertSame('381', $this->value($xpath, '/cn:CreditNote/cbc:CreditNoteTypeCode'));
        $this->assertSame($invoice->Number, $this->value($xpath, '//cac:BillingReference/cac:InvoiceDocumentReference/cbc:ID'));
        $this->assertNotSame('', $this->value($xpath, '//cac:BillingReference/cac:InvoiceDocumentReference/cbc:IssueDate'));
        $this->assertSame('3', $this->value($xpath, '//cac:CreditNoteLine/cbc:CreditedQuantity'));
        $this->assertSame(0, $xpath->query('//cac:PaymentMeans')->length);
        $this->assertSame('34.95', $this->value($xpath, '//cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount'));
    }

    /**
     * NLCIUS: the same file without what it doesn't recommend.
     */
    public function testNlcius(): void
    {
        $this->dutchSeller(['EInvoiceEmbedPdf' => false, 'LegalForm' => 'B.V.']);
        $order = $this->sale(['Mug' => [10, 3, 0.21], 'Used camera' => [250, 1]], ['Verzendkosten' => 4.95, 'Korting' => -5]);
        $this->classifyAsMargin($order);
        $invoice = InvoiceService::invoiceForOrder($this->addressed($order, 'NL'));
        $memo = CreditMemoService::creditMemoForInvoice($invoice);
        $service = EInvoiceService::singleton();
        $xpath = $this->xpath($service->render($invoice, 'nlcius'));
        $memoPath = $this->xpath($service->render($memo, 'nlcius'));

        $this->assertSame('urn:cen.eu:en16931:2017#compliant#urn:fdc:nen.nl:nlcius:v1.0', $this->value($xpath, '/inv:Invoice/cbc:CustomizationID'));
        $this->assertSame(0, $xpath->query('//cbc:TaxExemptionReasonCode')->length, 'BR-NL-35');
        $this->assertNotSame('', $this->value($xpath, '//cbc:TaxExemptionReason'));
        $this->assertSame(0, $xpath->query('//cbc:AllowanceChargeReasonCode')->length, 'BR-NL-32, BR-NL-34');
        $this->assertSame(0, $xpath->query('//cbc:CountrySubentity')->length, 'BR-NL-28');
        $this->assertSame(0, $xpath->query('//cbc:CompanyLegalForm')->length, 'BR-NL-26');
        $this->assertSame(0, $xpath->query('//cac:PayeeFinancialAccount/cbc:Name')->length, 'BR-NL-30');
        $this->assertSame('0106', $xpath->query('//cac:AccountingSupplierParty//cac:PartyLegalEntity/cbc:CompanyID/@schemeID')->item(0)->nodeValue, 'BR-NL-1');
        $this->assertSame($invoice->Number, $this->value($memoPath, '//cac:BillingReference/cac:InvoiceDocumentReference/cbc:ID'));
        $this->assertSame(0, $memoPath->query('//cac:BillingReference//cbc:IssueDate')->length, 'BR-NL-24');
    }

    public function testFileNames(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $service = EInvoiceService::singleton();

        $this->assertSame($invoice->Number . '.xml', $service->fileName($invoice));
        $this->assertSame($invoice->Number . '-nlcius.xml', $service->fileName($invoice, 'nlcius'));
    }

    private function classifyAsMargin($order): void
    {
        $product = $this->item($order, 'Used camera')->Buyable();
        $product->TaxClassID = $this->taxClass('Margin', 0.21, 'margin')->ID;
        $product->write();
        $product->publishRecursive();
    }

    /**
     * @param list<string> $order
     */
    private function assertInOrder(\DOMXPath $xpath, array $order): void
    {
        $last = -1;
        foreach ($xpath->document->documentElement->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $position = array_search($child->localName, $order, true);
            $this->assertNotFalse($position, $child->localName . ' is known');
            $this->assertGreaterThanOrEqual($last, $position, $child->localName . ' is in the order of the schema');
            $last = (int) $position;
        }
    }
}
