<?php

namespace SilverShop\EInvoice\Tests;

use SilverShop\EInvoice\EInvoiceExport;
use SilverShop\EInvoice\EInvoiceService;
use SilverShop\EInvoice\Storage\EInvoiceData;
use SilverShop\EInvoice\Storage\EInvoiceFile;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\DocumentEmailService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tests\ExclusiveTaxTestModifier;
use SilverShop\Invoicing\Tests\NamedTestModifier;
use SilverShop\Invoicing\Tests\RatedCostTestExtension;
use SilverShop\Invoicing\Tests\TestDetailedOrderItem;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use ZipArchive;

/**
 * The data is recorded when a document is issued, the file is kept from its first use, the email can carry it, and a period is
 * exported as a ZIP.
 */
class EInvoiceStorageTest extends SapphireTest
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

    public function testRecordedWhenIssued(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());

        $data = EInvoiceData::of($invoice);
        $this->assertNotNull($data);
        $this->assertTrue((bool) $data->AtIssue);
        $this->assertSame($invoice->Number, $data->invoice()->number);
        $this->assertNull(EInvoiceFile::of($invoice, 'peppol-bis-3'), 'The file is made when it is used');
    }

    /**
     * The details of the shop change after the invoice was issued: the e-invoice keeps those of the moment of issue, like the PDF.
     */
    public function testTheDetailsOfTheMomentOfIssue(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $this->dutchSeller(['InvoiceSellerName' => 'New Name B.V.', 'LegalName' => 'New Name B.V.']);
        $service = EInvoiceService::singleton();

        $this->assertStringContainsString('Bonenbranderij Noord B.V.', $service->xml($invoice, null, 'download'));
        $this->assertStringContainsString('Bonenbranderij Noord B.V.', $service->xml($invoice, 'nlcius', 'download'));
    }

    public function testKeptFromTheFirstUse(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $service = EInvoiceService::singleton();
        $xml = $service->xml($invoice, null, 'download');
        $file = EInvoiceFile::of($invoice, 'peppol-bis-3');

        $this->assertNotNull($file);
        $this->assertSame('download', $file->Reason);
        $this->assertSame(hash('sha256', $xml), $file->Checksum);
        $this->assertTrue((bool) $file->WithPdf);
        $this->assertSame($xml, $file->keptXml());

        // A later setting doesn't change the kept file.
        $this->dutchSeller(['EInvoiceEmbedPdf' => false]);
        DBDatetime::set_mock_now('2027-01-15 09:00:00');
        $this->assertSame($xml, $service->xml($invoice, null, 'export'));
        $this->assertSame('download', EInvoiceFile::of($invoice, 'peppol-bis-3')->Reason);
    }

    public function testAFileThatIsGoneIsMadeAgain(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $service = EInvoiceService::singleton();
        $xml = $service->xml($invoice);
        $file = EInvoiceFile::of($invoice, 'peppol-bis-3');
        Injector::inst()->get(AssetStore::class)->delete($file->FileName, $file->FileHash);

        $this->assertNull($file->keptXml());
        $this->assertSame($xml, $service->xml($invoice));
        $this->assertSame($xml, EInvoiceFile::of($invoice, 'peppol-bis-3')->keptXml(), 'Saved again');
    }

    public function testADocumentIssuedBeforeTheModule(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        DB::query('DELETE FROM "SilverShop_EInvoiceData"');

        EInvoiceService::singleton()->xml($invoice);
        $this->assertFalse((bool) EInvoiceData::of($invoice)->AtIssue);
    }

    public function testTheTaskRecordsOlderDocuments(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $old = InvoiceService::invoiceForOrder($this->mugs());
        DB::query('DELETE FROM "SilverShop_EInvoiceData"');
        DB::prepared_query('UPDATE "SilverShop_Invoice" SET "PaymentStatus" = NULL WHERE "ID" = ?', [$old->ID]);

        $task = new \SilverShop\EInvoice\Task\EInvoiceRecordTask();
        $buffer = new \Symfony\Component\Console\Output\BufferedOutput();
        $output = new \SilverStripe\PolyExecution\PolyOutput(\SilverStripe\PolyExecution\PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer);
        $input = new \Symfony\Component\Console\Input\ArrayInput([], new \Symfony\Component\Console\Input\InputDefinition($task->getOptions()));
        $this->assertSame(0, $task->run($input, $output));

        $this->assertFalse((bool) EInvoiceData::of($invoice)?->AtIssue);
        $this->assertNull(EInvoiceData::of($old));
        $this->assertStringContainsString('1 recorded, 1 skipped', $buffer->fetch());
    }

    public function testNothingRecordedCanChange(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        EInvoiceService::singleton()->xml($invoice);
        $file = EInvoiceFile::of($invoice, 'peppol-bis-3');
        $file->Checksum = str_repeat('0', 64);
        try {
            $file->write();
            $this->fail('A kept file can change');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('can\'t be changed', $e->getMessage());
        }

        $data = EInvoiceData::of($invoice);
        $data->Data = '{}';
        $this->expectException(ValidationException::class);
        $data->write();
    }

    public function testAttachedToTheEmail(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->addressed($this->mugs(), 'NL'));
        $this->clearEmails();
        DocumentEmailService::send($invoice);
        $this->assertSame(['application/pdf'], array_column($this->findEmail('sanne@example.com')['AttachedFiles'], 'mimetype'));

        // Switched on: not for a consumer, whose bookkeeping doesn't read it.
        $this->dutchSeller(['EInvoiceAttachToEmail' => true]);
        $this->clearEmails();
        DocumentEmailService::send($invoice);
        $this->assertSame(['application/pdf'], array_column($this->findEmail('sanne@example.com')['AttachedFiles'], 'mimetype'));

        // A business customer gets it.
        $invoice = InvoiceService::invoiceForOrder($this->addressed($this->mugs(), 'NL', 'Atelier De Vries'));
        $this->clearEmails();
        DocumentEmailService::send($invoice);
        $files = $this->findEmail('sanne@example.com')['AttachedFiles'];
        $this->assertSame(['application/pdf', 'application/xml'], array_column($files, 'mimetype'));
        $this->assertSame($invoice->Number . '.xml', $files[1]['filename']);
        $this->assertSame(EInvoiceFile::of($invoice, 'peppol-bis-3')->keptXml(), $files[1]['contents']);
        $this->assertSame('email', EInvoiceFile::of($invoice, 'peppol-bis-3')->Reason);
    }

    public function testExportOfAPeriod(): void
    {
        $this->dutchSeller(['EInvoiceEmbedPdf' => false]);
        $first = InvoiceService::invoiceForOrder($this->mugs());
        $memo = CreditMemoService::creditMemoForInvoice($first);
        $old = InvoiceService::invoiceForOrder($this->mugs());
        DB::prepared_query('UPDATE "SilverShop_Invoice" SET "PaymentStatus" = NULL WHERE "ID" = ?', [$old->ID]);
        DB::prepared_query('DELETE FROM "SilverShop_EInvoiceData" WHERE "DocumentID" = ? AND "DocumentClass" = ?', [$old->ID, $old->ClassName]);
        $later = InvoiceService::invoiceForOrder($this->mugs());
        DB::prepared_query('UPDATE "SilverShop_Invoice" SET "Issued" = ? WHERE "ID" = ?', ['2027-01-03 10:00:00', $later->ID]);

        $export = EInvoiceExport::singleton()->zip('2026-12-01', '2026-12-31');
        $this->assertSame(2, $export['count']);
        $this->assertSame('e-invoices-2026-12-01-2026-12-31.zip', $export['fileName']);
        $names = $this->namesIn($export['zip']);
        sort($names);
        $expected = [$first->Number . '.xml', $memo->Number . '.xml', 'skipped.txt'];
        sort($expected);
        $this->assertSame($expected, $names);
        $this->assertStringContainsString($old->Number, implode("\n", $export['skipped']));
        $this->assertSame('export', EInvoiceFile::of($first, 'peppol-bis-3')->Reason);
    }

    public function testTheExportButton(): void
    {
        $this->dutchSeller(['EInvoiceEmbedPdf' => false]);
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $grid = \SilverStripe\Forms\GridField\GridField::create('Invoices', 'Invoices', \SilverShop\Invoicing\ShopInvoice::get());
        $button = new \SilverShop\EInvoice\Admin\EInvoiceExportButton();
        $this->assertSame(['exporteinvoices'], $button->getActions($grid));

        $response = $button->handleAction($grid, 'exporteinvoices', [], ['EInvoiceExportFrom' => '2026-12-01', 'EInvoiceExportTo' => '2026-12-31']);
        $this->assertSame('application/zip', $response->getHeader('Content-Type'));
        $this->assertStringContainsString('e-invoices-2026-12-01-2026-12-31.zip', (string) $response->getHeader('Content-Disposition'));
        $this->assertSame([$invoice->Number . '.xml'], $this->namesIn((string) $response->getBody()));
    }

    public function testOnTheDocumentAndInTheSettings(): void
    {
        $this->dutchSeller();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $summary = (string) $invoice->getCMSFields()->dataFieldByName('SummaryEInvoice')?->getValue();
        $this->assertStringContainsString('Peppol BIS Billing 3.0', $summary);
        $names = array_map(static fn ($field): string => (string) $field->getName(), $invoice->getCMSActions()->toArray());
        $this->assertNotEmpty(array_filter($names, static fn (string $name): bool => str_contains($name, 'downloadEInvoice')));
        $this->assertStringEndsWith('einvoice/invoice/' . $invoice->ID, $invoice->EInvoiceURL());

        EInvoiceService::singleton()->xml($invoice);
        $summary = (string) $this->reload($invoice)->getCMSFields()->dataFieldByName('SummaryEInvoice')?->getValue();
        $this->assertStringContainsString(EInvoiceFile::of($invoice, 'peppol-bis-3')->Checksum, $summary);

        $fields = \SilverStripe\SiteConfig\SiteConfig::current_site_config()->getCMSFields();
        foreach (['EInvoiceSyntax', 'EInvoicePeppolId', 'EInvoiceContact', 'EInvoiceEmbedPdf', 'EInvoiceAttachToEmail'] as $name) {
            $this->assertNotNull($fields->dataFieldByName($name), $name);
        }
    }

    /**
     * @return list<string>
     */
    private function namesIn(string $zipData): array
    {
        $path = tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($path, $zipData);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        unlink($path);

        return $names;
    }
}
