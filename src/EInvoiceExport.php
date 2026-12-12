<?php

namespace SilverShop\EInvoice;

use RuntimeException;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverStripe\Core\Injector\Injectable;
use ZipArchive;

/**
 * The e-invoices of a period, for the bookkeeper: one ZIP with the XML of every invoice and credit memo issued in it, by date of
 * issue. A document that has none (from before invoicing 1.3) is listed in `skipped.txt` in the ZIP, with the reason.
 */
class EInvoiceExport
{
    use Injectable;

    /**
     * @param string $from Y-m-d, the first day
     * @param string $to Y-m-d, the last day
     * @return array{zip: string, fileName: string, count: int, skipped: list<string>}
     */
    public function zip(string $from, string $to, ?string $syntax = null): array
    {
        [$from, $to] = self::period($from, $to);
        $service = EInvoiceService::singleton();
        $syntax = $service->syntax($syntax);
        $path = tempnam(sys_get_temp_dir(), 'einvoice');
        if ($path === false) {
            throw new RuntimeException('No temporary file for the export.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export could not be made.');
        }

        $count = 0;
        $skipped = [];
        foreach ($this->documents($from, $to) as $document) {
            if (!$document->canView()) {
                continue;
            }
            try {
                $zip->addFromString($service->fileName($document, $syntax), $service->xml($document, $syntax, 'export'));
                $count++;
            } catch (NotAvailableException $e) {
                $skipped[] = $document->Number . ': ' . $e->getMessage();
            }
        }
        $summary = _t(self::class . '.SUMMARY', 'E-invoices issued from {from} to {to}: {count}.', [
            'from' => $from,
            'to' => $to,
            'count' => $count,
        ]);
        if ($skipped) {
            $zip->addFromString('skipped.txt', implode("\n", [$summary, '', ...$skipped]) . "\n");
        } elseif ($count === 0) {
            $zip->addFromString('skipped.txt', $summary . "\n");
        }
        $zip->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return [
            'zip' => $content,
            'fileName' => sprintf('e-invoices-%s-%s.zip', $from, $to),
            'count' => $count,
            'skipped' => $skipped,
        ];
    }

    /**
     * The invoices and credit memos issued in the period, by date of issue.
     *
     * @return list<ShopInvoice|ShopCreditMemo>
     */
    public function documents(string $from, string $to): array
    {
        [$from, $to] = self::period($from, $to);
        $documents = [];
        foreach ([ShopInvoice::class, ShopCreditMemo::class] as $class) {
            foreach ($class::get()->filter([
                'Status' => 'Issued',
                'Issued:GreaterThanOrEqual' => $from . ' 00:00:00',
                'Issued:LessThanOrEqual' => $to . ' 23:59:59',
            ]) as $document) {
                $documents[] = $document;
            }
        }
        usort($documents, static fn ($a, $b): int => [(string) $a->Issued, (string) $a->Number] <=> [(string) $b->Issued, (string) $b->Number]);

        return $documents;
    }

    /**
     * Two dates in order; a date that isn't one is the first or last day of the last month.
     *
     * @return array{string, string}
     */
    public static function period(string $from, string $to): array
    {
        $valid = static fn (string $date): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) !== false;
        $from = $valid($from) ? $from : date('Y-m-01', strtotime('first day of last month'));
        $to = $valid($to) ? $to : date('Y-m-t', strtotime('last day of last month'));

        return $from <= $to ? [$from, $to] : [$to, $from];
    }
}
