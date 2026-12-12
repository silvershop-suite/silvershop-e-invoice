<?php

namespace SilverShop\EInvoice\Task;

use SilverShop\EInvoice\EInvoiceService;
use SilverShop\EInvoice\NotAvailableException;
use SilverShop\EInvoice\Storage\EInvoiceData;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Throwable;

/**
 * Records the e-invoice data of every issued document that has none: those issued before this module was installed. Run it once
 * after installing, before the shop changes its address or bank account, because until then their e-invoices follow the shop's
 * details as they are. Documents from before invoicing 1.3 are skipped. It can be run again.
 *
 *   vendor/bin/sake tasks:einvoice-record
 */
class EInvoiceRecordTask extends BuildTask
{
    protected static string $commandName = 'einvoice-record';

    protected string $title = 'Record the e-invoice data of issued invoices and credit memos';

    protected static string $description = 'Records the e-invoice data of every issued invoice and credit memo that has none yet, '
        . 'with the details of the shop as they are now.';

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $service = EInvoiceService::singleton();
        $failed = 0;
        foreach ([ShopInvoice::class, ShopCreditMemo::class] as $class) {
            $recorded = 0;
            $skipped = 0;
            foreach ($class::get()->filter('Status', 'Issued')->column('ID') as $id) {
                $document = $class::get()->byID($id);
                if (!$document || EInvoiceData::of($document)) {
                    continue;
                }
                try {
                    $service->data($document);
                    $recorded++;
                } catch (NotAvailableException $e) {
                    $skipped++;
                } catch (Throwable $e) {
                    $failed++;
                    $output->writeln($document->Number . ': ' . $e->getMessage());
                }
            }
            $output->writeln(sprintf('%s: %d recorded, %d skipped (before invoicing 1.3)', $class::singleton()->i18n_plural_name(), $recorded, $skipped));
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
