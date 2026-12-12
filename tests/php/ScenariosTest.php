<?php

namespace SilverShop\EInvoice\Tests;

use SilverShop\EInvoice\EInvoiceService;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tests\ExclusiveTaxTestModifier;
use SilverShop\Invoicing\Tests\NamedTestModifier;
use SilverShop\Invoicing\Tests\RatedCostTestExtension;
use SilverShop\Invoicing\Tests\TestDetailedOrderItem;
use SilverShop\Model\Order;
use SilverStripe\Dev\SapphireTest;

/**
 * The e-invoices of a webshop in the situations of the invoicing plan, with silvershop-suite/vat-compliance (VAT numbers,
 * intra-Community supply, reverse charge, export) and silvershop-suite/store-profile (the shop's details in fields): the
 * calculation rules and the categories of each. With EINVOICE_SAMPLES=<folder> the XML files are written there, to be checked
 * against the UBL schema and the Schematron rules of EN 16931 and Peppol (journal/tools/agents/einvoice/validate.sh).
 */
class ScenariosTest extends SapphireTest
{
    use EInvoiceTestHelpers {
        setUp as private setUpOrdersAndPayments;
    }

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

    protected function setUp(): void
    {
        $this->setUpOrdersAndPayments();
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->requireModule('silvershop-suite/store-profile');
        $this->euros();
    }

    public function testDutchShop(): void
    {
        $this->dutchSeller(['InvoicePaymentDays' => 14, 'EInvoiceEmbedPdf' => true]);
        $goods = ['Koffiebonen Brazilië 1 kg' => [24.95, 2, 0.09], 'Koffiemok wit' => [12.95, 3, 0.21], 'Thee Earl Grey' => [3.49, 4, 0.09]];

        // 1. A business in the Netherlands: two rates, shipping and a discount, to be paid in 14 days. The PDF is inside.
        $order = $this->addressed($this->sale($goods, ['Verzendkosten' => 6.95, 'Korting' => -5.00]), 'NL', 'Bakkerij De Korrel B.V.', 'NL123456782B01', '2026-12-09 10:00:00');
        $invoice = InvoiceService::invoiceForOrder($order);
        $einvoice = $this->check('01-nl-business', $invoice, ['S 9', 'S 21'], ['nlcius']);
        $this->assertSame('9944:NL123456782B01', $einvoice->buyer->endpoint?->participant());
        $this->assertSame('2026-12-09', $einvoice->delivery?->date);
        $this->assertNotNull($einvoice->paymentMeans);
        $this->dutchSeller(['InvoicePaymentDays' => 14, 'EInvoiceEmbedPdf' => false]);
        $this->check('01b-nl-business-credit-note', CreditMemoService::creditMemoForItems(
            $invoice,
            [$this->item($invoice->Order(), 'Koffiemok wit')->ID => 1],
            null,
            true
        ), ['S 21'], ['nlcius']);

        // 2. A consumer in the Netherlands, paid at the checkout: nothing to pay, no electronic address.
        $order = $this->addressed($this->sale($goods, ['Verzendkosten' => 6.95]), 'NL');
        $this->purchase($order, (float) $order->Total);
        $einvoice = $this->check('02-nl-consumer', $this->invoiceOf($order), ['S 9', 'S 21'], ['nlcius']);
        $this->assertSame(0, $einvoice->totals->payable);
        $this->assertNull($einvoice->buyer->endpoint);

        // 4. Goods to a business in Belgium: intra-Community supply, the VAT taken out of the price at the checkout.
        $order = $this->euSale(['Espressomachine' => [726, 1, 0.21]], ['Verzendkosten' => 12.10], 'BE', 'BE0987654394');
        $invoice = InvoiceService::invoiceForOrder($order);
        $einvoice = $this->check('04-nl-goods-to-be-business', $invoice, ['K 0']);
        $this->assertSame('VATEX-EU-IC', $einvoice->vat[0]->exemptionCode);
        $this->assertSame('0208:0987654394', $einvoice->buyer->endpoint?->participant());
        $this->assertSame('BE', $einvoice->delivery?->address?->country);
        $this->assertNotNull($einvoice->delivery?->date, 'BR-IC-11');
        $this->check('04b-nl-goods-to-be-business-credit-note', CreditMemoService::creditMemoForInvoice($invoice), ['K 0']);

        // 5. A download to a business in Germany: reverse charge.
        $order = $this->euSale(['E-book Koffie zetten' => [12.10, 1, 0.21]], [], 'DE', 'DE123456789', ['E-book Koffie zetten']);
        $einvoice = $this->check('05-nl-download-to-de-business', InvoiceService::invoiceForOrder($order), ['AE 0']);
        $this->assertSame('VATEX-EU-AE', $einvoice->vat[0]->exemptionCode);
        $this->assertSame('9930:DE123456789', $einvoice->buyer->endpoint?->participant());

        // 6. Export to a business in Switzerland.
        $order = $this->euSale(['Koffiemolen' => [121, 1, 0.21]], ['Verzendkosten' => 12.10], 'CH', 'CHE-123.456.789 MWST');
        $einvoice = $this->check('06-nl-export-ch', InvoiceService::invoiceForOrder($order), ['G 0']);
        $this->assertSame('VATEX-EU-G', $einvoice->vat[0]->exemptionCode);
        $this->assertSame('9927:CHE123456789MWST', $einvoice->buyer->endpoint?->participant());

        // 7. A zero rate, 8. exempt, 9. a margin item, next to a standard rate, to a business.
        $business = ['Bakkerij De Korrel B.V.', 'NL123456782B01'];
        $order = $this->addressed($this->sale(['Koffiemok wit' => [12.95, 2, 0.21], 'Krant' => [3.00, 2]]), 'NL', ...$business);
        $this->classify($order, 'Krant', $this->taxClass('Nultarief', 0, 'zero'));
        $this->check('07-nl-zero-rated', InvoiceService::invoiceForOrder($order), ['S 21', 'Z 0']);

        $order = $this->addressed($this->sale(['Koffiemok wit' => [12.95, 2, 0.21], 'Barista-cursus' => [149, 1]]), 'NL', ...$business);
        $class = $this->taxClass('Onderwijs', 0, 'exempt', 'Vrijgesteld, art. 11 lid 1 onderdeel o Wet OB');
        $class->VatExemptionCode = 'VATEX-EU-132-1I';
        $class->write();
        $this->classify($order, 'Barista-cursus', $class);
        $einvoice = $this->check('08-nl-exempt', InvoiceService::invoiceForOrder($order), ['S 21', 'E 0']);
        $this->assertSame('VATEX-EU-132-1I', $einvoice->vat[1]->exemptionCode);

        $order = $this->addressed($this->sale(['Koffiemok wit' => [12.95, 2, 0.21], 'Gebruikte espressomachine' => [350, 1]], ['Verzendkosten' => 6.95]), 'NL', ...$business);
        $this->classify($order, 'Gebruikte espressomachine', $this->taxClass('Marge', 0.21, 'margin'));
        $einvoice = $this->check('09-nl-margin', InvoiceService::invoiceForOrder($order), ['S 21', 'E 0']);
        $this->assertSame('VATEX-EU-F', $einvoice->vat[1]->exemptionCode);

        // 13. Prices without VAT, the VAT added by a tax modifier.
        $order = $this->addressed($this->sale(['Koffiemok wit' => [10.70, 3, 0.21]], ['BTW' => [ExclusiveTaxTestModifier::class, 6.74]]), 'NL', 'Bakkerij De Korrel B.V.', 'NL123456782B01');
        $this->check('13-nl-business-prices-without-vat', InvoiceService::invoiceForOrder($order), ['S 21']);
    }

    public function testSmallBusiness(): void
    {
        $this->dutchSeller(['InvoiceSmallBusiness' => true, 'InvoicePaymentDays' => 14]);
        $order = $this->addressed($this->sale(['Handgemaakte mok' => [18.50, 2], 'Theedoek' => [9.95, 1]], ['Verzendkosten' => 4.95]), 'NL', 'Bakkerij De Korrel B.V.', 'NL123456782B01');
        $invoice = InvoiceService::invoiceForOrder($order);
        $einvoice = $this->check('10-nl-small-business', $invoice, ['E 0']);
        $this->assertNotEmpty($einvoice->vat[0]->exemptionReason);
        $this->check('10b-nl-small-business-credit-note', CreditMemoService::creditMemoForInvoice($invoice), ['E 0']);
    }

    public function testBelgianShop(): void
    {
        $this->belgianSeller(['InvoicePaymentDays' => 30]);
        $this->language('nl_NL');
        $order = $this->addressed($this->sale([
            'Koffiebonen Ethiopië 1 kg' => [27.50, 2, 0.06],
            'Espressokopje porselein' => [8.95, 6, 0.21],
        ], ['Verzendkosten' => 7.95]), 'BE', 'Brasserie Het Anker BV', 'BE0987654394', '2026-12-08 10:00:00');
        $invoice = InvoiceService::invoiceForOrder($order);
        $einvoice = $this->check('03-be-domestic-business', $invoice, ['S 6', 'S 21']);
        $this->assertSame('0208:0123456749', $einvoice->seller->endpoint?->participant());
        $this->assertSame('0208:0987654394', $einvoice->buyer->endpoint?->participant());
        $this->assertSame('0208:0987654394', $einvoice->buyer->legalId?->participant());
        $this->assertSame('BE68539007547034', $einvoice->paymentMeans?->iban);
        $memo = CreditMemoService::creditMemoForItems($invoice, [$this->item($invoice->Order(), 'Espressokopje porselein')->ID => 2], null, true);
        $einvoice = $this->check('03b-be-domestic-business-credit-note', $memo, ['S 21']);
        // KB nr. 4 art. 4: "Btw terug te storten aan de Staat …", as on the PDF.
        $this->assertNotSame([], $einvoice->notes);
    }

    /**
     * A German shop with a Steuernummer and no USt-IdNr., which receives e-invoices on its GLN.
     */
    public function testGermanShopWithATaxNumber(): void
    {
        $this->language('de_DE');
        $this->seller('DE', 'Kaffeerösterei Elbe e.K.', '', 'HRA 98765', 'Elbchaussee 8', '22763', 'Hamburg', [
            'InvoiceTaxNumber' => '27/123/45678',
            'TaxNumber' => '27/123/45678',
            'BankAccount' => 'IBAN DE89 3704 0044 0532 0130 00, BIC COBADEFFXXX',
            'EInvoicePeppolId' => '0088:4000001000005',
            'ContactPhone' => '+49 40 1234567',
            'ContactEmail' => 'rechnung@kaffee-elbe.example',
            'EInvoiceContact' => 'Buchhaltung',
            'InvoicePaymentDays' => 14,
            'EInvoiceEmbedPdf' => false,
        ]);
        $order = $this->addressed($this->sale([
            'Kaffeebohnen Hamburg 500 g' => [12.90, 4, 0.07],
            'Milchkännchen' => [16.50, 1, 0.19],
        ], ['Versandkosten' => 4.90]), 'DE', 'Café Hafenblick GmbH', 'DE811234567', '2026-12-09 10:00:00');
        $einvoice = $this->check('11-de-seller-tax-number', InvoiceService::invoiceForOrder($order), ['S 7', 'S 19']);
        $this->assertNull($einvoice->seller->vatId);
        $this->assertSame('27/123/45678', $einvoice->seller->taxRegistrationId);
        $this->assertSame('HRA 98765', $einvoice->seller->legalId?->value);
        $this->assertSame('2026-12-09', $einvoice->delivery?->date, 'Germany: the date of supply always');
    }

    /**
     * @param list<string> $categories the breakdown, "category rate"
     * @param list<string> $syntaxes other syntaxes to write too
     */
    private function check(string $name, ShopInvoice|ShopCreditMemo|null $document, array $categories, array $syntaxes = [])
    {
        $this->assertNotNull($document, $name);
        $this->assertTrue($document->isIssued(), $name . ': ' . $document->IssueProblem);
        $einvoice = $this->einvoice($document);
        $this->assertRules($einvoice, $document);
        $this->assertSame($categories, array_keys($this->breakdownOf($einvoice)), $name);
        $dir = (string) getenv('EINVOICE_SAMPLES');
        if ($dir !== '') {
            $service = EInvoiceService::singleton();
            file_put_contents($dir . '/' . $name . '.xml', $service->render($document, 'peppol-bis-3'));
            foreach ($syntaxes as $syntax) {
                file_put_contents($dir . '/' . $name . '-' . $syntax . '.xml', $service->render($document, $syntax));
            }
        }

        return $einvoice;
    }

    private function invoiceOf(Order $order): ShopInvoice
    {
        return ShopInvoice::get()->filter(['OrderID' => $order->ID, 'Status' => 'Issued'])->first();
    }

    private function classify(Order $order, string $title, $class): void
    {
        $product = $this->item($order, $title)->Buyable();
        $product->TaxClassID = $class->ID;
        $product->write();
        $product->publishRecursive();
    }
}
