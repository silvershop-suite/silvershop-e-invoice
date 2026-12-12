<?php

namespace SilverShop\EInvoice\Tests;

use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tests\ExclusiveTaxTestModifier;
use SilverShop\Invoicing\Tests\NamedTestModifier;
use SilverShop\Invoicing\Tests\RatedCostTestExtension;
use SilverShop\Invoicing\Tests\TestDetailedOrderItem;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

/**
 * The download: staff and the customer who placed the order, nobody else.
 */
class EInvoiceControllerTest extends FunctionalTest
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

    public function testStaff(): void
    {
        $this->dutchSeller(['EInvoiceEmbedPdf' => false]);
        $invoice = InvoiceService::invoiceForOrder($this->mugs());

        $response = $this->get('einvoice/invoice/' . $invoice->ID);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('application/xml', (string) $response->getHeader('Content-Type'));
        $this->assertStringContainsString('filename="' . $invoice->Number . '.xml"', (string) $response->getHeader('Content-Disposition'));
        $this->assertStringContainsString('<cbc:ID>' . $invoice->Number . '</cbc:ID>', (string) $response->getBody());

        $response = $this->get('einvoice/invoice/' . $invoice->ID . '?syntax=nlcius');
        $this->assertStringContainsString('nlcius', (string) $response->getBody());
    }

    public function testCustomerAndOthers(): void
    {
        $this->dutchSeller(['EInvoiceEmbedPdf' => false]);
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $this->logOut();
        $this->autoFollowRedirection = false;

        // A guest gets the login form.
        $this->assertSame(302, $this->get('einvoice/invoice/' . $invoice->ID)->getStatusCode());

        $customer = Member::create(['Email' => 'customer@example.com']);
        $customer->write();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "MemberID" = ? WHERE "ID" = ?', [$customer->ID, $invoice->OrderID]);
        $this->logInAs($customer);
        $this->assertSame(200, $this->get('einvoice/invoice/' . $invoice->ID)->getStatusCode());

        $other = Member::create(['Email' => 'other@example.com']);
        $other->write();
        $this->logInAs($other);
        $this->assertSame(404, $this->get('einvoice/invoice/' . $invoice->ID)->getStatusCode());
    }

    public function testNoneForAnOldDocument(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        DB::prepared_query('UPDATE "SilverShop_Invoice" SET "PaymentStatus" = NULL WHERE "ID" = ?', [$invoice->ID]);
        DB::query('DELETE FROM "SilverShop_EInvoiceData"');

        $response = $this->get('einvoice/invoice/' . $invoice->ID);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('before invoicing 1.3', (string) $response->getBody());
    }
}
