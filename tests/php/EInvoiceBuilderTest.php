<?php

namespace SilverShop\EInvoice\Tests;

use SilverShop\EInvoice\Build\EInvoiceBuilder;
use SilverShop\EInvoice\NotAvailableException;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tests\ExclusiveTaxTestModifier;
use SilverShop\Invoicing\Tests\NamedTestModifier;
use SilverShop\Invoicing\Tests\RatedCostTestExtension;
use SilverShop\Invoicing\Tests\TestDetailedOrderItem;
use SilverShop\Model\Order;
use SilverShop\Model\TaxClass;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;

/**
 * The EN 16931 model of an issued document: the same VAT and total as the PDF to the cent, the calculation rules of EN 16931, the
 * categories as Peppol allows them, and the references.
 */
class EInvoiceBuilderTest extends SapphireTest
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

    /**
     * A book of 25.00 with 9% and three mugs of 10.00 with 21%, shipping 6.95 that follows the goods. The VAT table of the PDF:
     * 9% 25.83 + 2.33, 21% 27.93 + 5.86. The book and its part of the shipping share 25.83 as 22.93 and 2.90, the mugs and
     * theirs 27.93 as 24.80 and 3.13.
     */
    public function testTwoRatesAndShipping(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->sale(['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]], ['Shipping' => 6.95]));
        $einvoice = $this->einvoice($invoice);

        $this->assertSame(['S 9' => ['25.83', '2.33'], 'S 21' => ['27.93', '5.86']], $this->breakdownOf($einvoice));
        $this->assertSame(['charge S 9: 2.90 Shipping', 'charge S 21: 3.13 Shipping'], $this->allowanceChargesOf($einvoice));
        $this->assertSame([2293, 2480], array_map(static fn ($line): int => $line->netAmount, $einvoice->lines));
        $this->assertSame(['22.9358', '8.2645'], array_map(static fn ($line): string => $line->netPrice, $einvoice->lines));
        $this->assertSame('FC', $einvoice->allowanceCharges[0]->reasonCode);
        $this->assertRules($einvoice, $invoice);
        $this->assertSame('61.95', $einvoice->money($einvoice->totals->payable));
        $this->assertSame('380', $einvoice->typeCode);
        $this->assertSame($invoice->Number, $einvoice->number);
        $this->assertSame('ORDER-' . $invoice->OrderID, $einvoice->buyerReference);
    }

    /**
     * A discount is an allowance per rate, the shipping a charge per rate; together they are the table of the PDF.
     */
    public function testDiscount(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->sale(
            ['Koffiebonen' => [24.95, 2, 0.09], 'Koffiemok' => [12.95, 3, 0.21], 'Thee' => [3.49, 4, 0.09]],
            ['Verzendkosten' => 6.95, 'Korting' => -5.00]
        ));
        $einvoice = $this->einvoice($invoice);

        $this->assertRules($einvoice, $invoice);
        $allowances = array_values(array_filter($einvoice->allowanceCharges, static fn ($each): bool => !$each->isCharge));
        $this->assertCount(2, $allowances);
        $this->assertSame(['Korting', 'Korting'], array_map(static fn ($each): string => $each->reason, $allowances));
        $this->assertSame(['95', '95'], array_map(static fn ($each): ?string => $each->reasonCode, $allowances));
        // 5.00 with VAT is split over the rates like the goods (63.86 at 9%, 38.85 at 21%): 3.11 / 1.09 + 1.89 / 1.21.
        $this->assertSame(441, $allowances[0]->amount + $allowances[1]->amount);
    }

    /**
     * Prices without VAT, and a tax modifier that adds it: the lines are without VAT already.
     */
    public function testPricesWithoutVat(): void
    {
        $this->dutchSeller();
        $order = $this->sale(['Mug' => [10, 5, 0.21]], ['VAT' => [ExclusiveTaxTestModifier::class, 10.50]]);
        $invoice = InvoiceService::invoiceForOrder($order);
        $einvoice = $this->einvoice($invoice);

        $this->assertSame(['S 21' => ['50.00', '10.50']], $this->breakdownOf($einvoice));
        $this->assertSame([], $einvoice->allowanceCharges);
        $this->assertSame('10.00', $einvoice->lines[0]->netPrice);
        $this->assertRules($einvoice, $invoice);
    }

    public function testConsumer(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->addressed($this->mugs(['Shipping' => 4.95]), 'NL'));
        $einvoice = $this->einvoice($invoice);

        $this->assertSame('Sanne de Vries', $einvoice->buyer->name);
        $this->assertNull($einvoice->buyer->vatId);
        $this->assertNull($einvoice->buyer->endpoint);
        $this->assertSame('Lindengracht 14', $einvoice->buyer->address->street);
        $this->assertSame('1015 KJ', $einvoice->buyer->address->postalCode);
        $this->assertSame('NL', $einvoice->buyer->address->country);
        $this->assertSame('sanne@example.com', $einvoice->buyer->email);
        $this->assertRules($einvoice, $invoice);
    }

    public function testSeller(): void
    {
        $this->dutchSeller();
        $einvoice = $this->einvoice(InvoiceService::invoiceForOrder($this->mugs()));
        $seller = $einvoice->seller;

        $this->assertSame('Bonenbranderij Noord B.V.', $seller->name);
        $this->assertSame('NL859012345B01', $seller->vatId);
        $this->assertSame('0106:81234567', $seller->endpoint?->participant());
        $this->assertSame('0106:81234567', $seller->legalId?->participant());
        $this->assertSame('Havenstraat 12', $seller->address->street);
        $this->assertSame('1011 AB', $seller->address->postalCode);
        $this->assertSame('Amsterdam', $seller->address->city);
        $this->assertSame('NL', $seller->address->country);
        $this->assertSame('NL91ABNA0417164300', $einvoice->paymentMeans?->iban);
        $this->assertSame('58', $einvoice->paymentMeans?->code);
        $this->assertSame($einvoice->number, $einvoice->paymentMeans?->paymentId);
    }

    /**
     * A shop that sets its electronic address itself.
     */
    public function testOwnPeppolId(): void
    {
        $this->dutchSeller(['EInvoicePeppolId' => '0088:4000001000005']);
        $einvoice = $this->einvoice(InvoiceService::invoiceForOrder($this->mugs()));

        $this->assertSame('0088:4000001000005', $einvoice->seller->endpoint?->participant());
    }

    /**
     * Something to pay and no term of the shop: due on the day of the invoice (BR-CO-25 wants a date or terms).
     */
    public function testDueNowWithoutATerm(): void
    {
        $this->dutchSeller(['InvoicePaymentText' => '', 'BankAccount' => '']);
        $einvoice = $this->einvoice(InvoiceService::invoiceForOrder($this->mugs()));

        $this->assertSame($einvoice->issueDate, $einvoice->dueDate);
        $this->assertNull($einvoice->paymentTerms);
        $this->assertGreaterThan(0, $einvoice->totals->payable);
    }

    public function testPaidInvoiceHasNothingToPay(): void
    {
        $this->dutchSeller();
        $order = $this->mugs();
        $this->purchase($order, 50);
        $invoice = ShopInvoice::get()->filter('OrderID', $order->ID)->first();
        $einvoice = $this->einvoice($invoice);

        $this->assertSame(5000, $einvoice->totals->prepaid);
        $this->assertSame(0, $einvoice->totals->payable);
        $this->assertNull($einvoice->dueDate);
        $this->assertRules($einvoice, $invoice);
    }

    public function testCreditNote(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->sale(['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]], ['Shipping' => 6.95]));
        $memo = CreditMemoService::creditMemoForItems($invoice, [$this->item($invoice->Order(), 'Mug')->ID => 1], null, true);
        $einvoice = $this->einvoice($memo);

        $this->assertTrue($einvoice->isCreditNote());
        $this->assertSame('381', $einvoice->typeCode);
        $this->assertSame($invoice->Number, $einvoice->precedingNumber);
        $this->assertSame(date('Y-m-d', strtotime((string) $invoice->Issued)), $einvoice->precedingDate);
        $this->assertNull($einvoice->paymentMeans);
        $this->assertRules($einvoice, $memo);
    }

    public function testZeroRateAndExempt(): void
    {
        $this->dutchSeller();
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Newspaper' => [3, 2], 'Course' => [50, 1]]);
        $this->classifyItem($order, 'Newspaper', $this->taxClass('Zero rate', 0, 'zero'));
        $class = $this->taxClass('Education', 0, 'exempt', 'Article 11(1)(o) Wet OB');
        $class->VatExemptionCode = 'VATEX-EU-132-1I';
        $class->write();
        $this->classifyItem($order, 'Course', $class);
        $invoice = InvoiceService::invoiceForOrder($order);
        $einvoice = $this->einvoice($invoice);

        $this->assertSame(['S 21' => ['41.32', '8.68'], 'Z 0' => ['6.00', '0.00'], 'E 0' => ['50.00', '0.00']], $this->breakdownOf($einvoice));
        $exempt = $einvoice->vat[2];
        $this->assertSame('VATEX-EU-132-1I', $exempt->exemptionCode);
        $this->assertSame('Article 11(1)(o) Wet OB', $exempt->exemptionReason);
        $this->assertNull($einvoice->vat[1]->exemptionReason, 'Z has no exemption reason (BR-Z-10)');
        $this->assertRules($einvoice, $invoice);
    }

    /**
     * Peppol has no category for the margin scheme: E with VATEX-EU-F, and no VAT, as on the PDF.
     */
    public function testMarginScheme(): void
    {
        $this->dutchSeller();
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Used camera' => [250, 1]]);
        $this->classifyItem($order, 'Used camera', $this->taxClass('Margin', 0.21, 'margin'));
        $invoice = InvoiceService::invoiceForOrder($order);
        $einvoice = $this->einvoice($invoice);

        $this->assertSame(['S 21' => ['41.32', '8.68'], 'E 0' => ['250.00', '0.00']], $this->breakdownOf($einvoice));
        $this->assertSame('VATEX-EU-F', $einvoice->vat[1]->exemptionCode);
        $this->assertSame('E', $einvoice->lines[1]->category);
        $this->assertSame('250.00', $einvoice->lines[1]->netPrice);
        $this->assertRules($einvoice, $invoice);
    }

    public function testSmallBusinessScheme(): void
    {
        $this->dutchSeller(['InvoiceSmallBusiness' => true]);
        $order = $this->sale(['Mug' => [10, 5]], ['Shipping' => 4.95]);
        $invoice = InvoiceService::invoiceForOrder($order);
        $einvoice = $this->einvoice($invoice);

        $this->assertSame(['E 0' => ['54.95', '0.00']], $this->breakdownOf($einvoice));
        $this->assertNotEmpty($einvoice->vat[0]->exemptionReason);
        $this->assertNull($einvoice->vat[0]->exemptionCode);
        $this->assertRules($einvoice, $invoice);
    }

    public function testDraftsAndOldDocumentsHaveNone(): void
    {
        $this->dutchSeller(['InvoiceAutoOnCapture' => false]);
        $draft = ShopInvoice::create(['OrderID' => $this->mugs()->ID]);
        $draft->write();
        $this->assertNotNull(EInvoiceBuilder::unavailableReason($draft));

        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        DB::prepared_query('UPDATE "SilverShop_Invoice" SET "PaymentStatus" = NULL WHERE "ID" = ?', [$invoice->ID]);
        $old = $this->reload($invoice);
        $this->assertTrue($old->IsFromBefore13());
        $this->assertStringContainsString('before invoicing 1.3', (string) EInvoiceBuilder::unavailableReason($old));
        $this->expectException(NotAvailableException::class);
        $this->einvoice($old);
    }

    public function testLinesFromBeforeTheCategories(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->sale(['Book' => [25, 1, 0.09], 'Map' => [5, 1]]));
        DB::prepared_query('UPDATE "SilverShop_InvoiceLine" SET "TaxCategory" = NULL, "UnitNet" = 0 WHERE "InvoiceID" = ?', [$invoice->ID]);
        $einvoice = $this->einvoice($this->reload($invoice));

        $this->assertSame(['S 9' => ['22.94', '2.06'], 'Z 0' => ['5.00', '0.00']], $this->breakdownOf($einvoice));
        $this->assertRules($einvoice, $this->reload($invoice));
    }

    public function testDataCanBeChangedByAnExtension(): void
    {
        $this->dutchSeller();
        EInvoiceBuilder::add_extension(OrderReferenceTestExtension::class);
        try {
            $einvoice = $this->einvoice(InvoiceService::invoiceForOrder($this->mugs()));
        } finally {
            EInvoiceBuilder::remove_extension(OrderReferenceTestExtension::class);
        }

        $this->assertSame('PO-4711', $einvoice->orderReference);
    }

    private function classifyItem(Order $order, string $title, TaxClass $class): void
    {
        $product = $this->item($order, $title)->Buyable();
        $product->TaxClassID = $class->ID;
        $product->write();
        $product->publishRecursive();
    }
}
