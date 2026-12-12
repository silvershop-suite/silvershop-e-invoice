<?php

namespace SilverShop\EInvoice;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use SilverShop\EInvoice\Build\EInvoiceBuilder;
use SilverShop\EInvoice\Model\Attachment;
use SilverShop\EInvoice\Model\EInvoice;
use SilverShop\EInvoice\Storage\EInvoiceData;
use SilverShop\EInvoice\Storage\EInvoiceFile;
use SilverShop\EInvoice\Writer\EInvoiceWriter;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\SiteConfig\SiteConfig;
use Throwable;

/**
 * The e-invoice of an issued invoice or credit memo: its data, recorded when it is issued, and its XML, kept from the first time
 * it is used.
 *
 * ```php
 * $xml = EInvoiceService::singleton()->xml($invoice, null, 'download'); // the shop's syntax
 * ```
 */
class EInvoiceService
{
    use Configurable;
    use Injectable;

    /**
     * The syntax when the shop chose none (Settings → Shop → E-invoice).
     */
    private static string $default_syntax = 'peppol-bis-3';

    /**
     * The syntaxes: name => title, writer (an EInvoiceWriter class) and the writer's options. See _config/einvoice.yml.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $syntaxes = [];

    /**
     * Whether the data is recorded when a document is issued. Off: the first time its e-invoice is made, with the details of
     * the shop as they are then.
     */
    private static bool $record_on_issue = true;

    /**
     * @return array<string, string> name => title
     */
    public function syntaxes(): array
    {
        $titles = [];
        foreach ((array) $this->config()->get('syntaxes') as $name => $syntax) {
            if (is_array($syntax) && !empty($syntax['writer'])) {
                $titles[(string) $name] = (string) ($syntax['title'] ?? $name);
            }
        }

        return $titles;
    }

    /**
     * A syntax that exists: the one asked for, else the shop's, else the default.
     */
    public function syntax(?string $name = null): string
    {
        $syntaxes = $this->syntaxes();
        foreach ([$name, (string) SiteConfig::current_site_config()->getField('EInvoiceSyntax'), (string) $this->config()->get('default_syntax')] as $each) {
            if ($each !== null && $each !== '' && isset($syntaxes[$each])) {
                return $each;
            }
        }
        if (!$syntaxes) {
            throw new InvalidArgumentException('No e-invoice syntax is configured.');
        }

        return (string) array_key_first($syntaxes);
    }

    /**
     * Why there is no e-invoice of the document, for staff. Null when there is one.
     */
    public function unavailableReason(ShopInvoice|ShopCreditMemo $document): ?string
    {
        return EInvoiceData::of($document) ? null : EInvoiceBuilder::unavailableReason($document);
    }

    /**
     * The data of the document: as it was recorded, else made now and recorded.
     *
     * @throws NotAvailableException
     */
    public function data(ShopInvoice|ShopCreditMemo $document): EInvoice
    {
        $recorded = EInvoiceData::of($document);
        if ($recorded) {
            return $recorded->invoice();
        }
        $invoice = Injector::inst()->get(EInvoiceBuilder::class)->build($document);
        try {
            return EInvoiceData::record($document, $invoice, false)->invoice();
        } catch (Throwable $e) {
            // Recorded at the same moment by somebody else?
            return EInvoiceData::of($document)?->invoice() ?? $invoice;
        }
    }

    /**
     * When a document is issued: records its data. Never throws, it may be in the middle of a payment; what fails here is done
     * the first time the e-invoice is used.
     */
    public function recordAtIssue(ShopInvoice|ShopCreditMemo $document): void
    {
        if (!$this->config()->get('record_on_issue') || EInvoiceData::of($document)) {
            return;
        }
        try {
            $invoice = Injector::inst()->get(EInvoiceBuilder::class)->build($document);
            EInvoiceData::record($document, $invoice, true);
        } catch (NotAvailableException $e) {
            return;
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('E-invoice, %s: the data could not be recorded at issue', $document->Number),
                ['exception' => $e]
            );
        }
    }

    /**
     * The kept file of the document in a syntax, made and kept now when there is none.
     *
     * @param string $reason why it is used for the first time: download, export, email or peppol
     * @throws NotAvailableException
     */
    public function file(ShopInvoice|ShopCreditMemo $document, ?string $syntax = null, string $reason = 'download'): EInvoiceFile
    {
        $syntax = $this->syntax($syntax);
        $kept = EInvoiceFile::of($document, $syntax);
        if ($kept) {
            return $kept;
        }
        $withPdf = $this->embedsPdf();

        return EInvoiceFile::keep($document, $syntax, $this->render($document, $syntax, $withPdf), $reason, $withPdf, $this->fileName($document, $syntax));
    }

    /**
     * The XML: the kept file. A file that is gone is made again from the recorded data.
     *
     * @throws NotAvailableException
     */
    public function xml(ShopInvoice|ShopCreditMemo $document, ?string $syntax = null, string $reason = 'download'): string
    {
        $file = $this->file($document, $syntax, $reason);
        $xml = $file->keptXml();
        if ($xml !== null) {
            return $xml;
        }
        $xml = $this->render($document, (string) $file->Syntax, (bool) $file->WithPdf);
        $file->restore($xml);

        return $xml;
    }

    /**
     * The XML as it would be made now, without keeping it.
     *
     * @throws NotAvailableException
     */
    public function render(ShopInvoice|ShopCreditMemo $document, ?string $syntax = null, ?bool $withPdf = null): string
    {
        $syntax = $this->syntax($syntax);
        $options = (array) ((array) $this->config()->get('syntaxes'))[$syntax];
        $invoice = $this->data($document);
        $attachment = ($withPdf ?? $this->embedsPdf()) ? $this->pdf($document, $invoice) : null;

        return $this->writer($syntax)->write($invoice, $options, $attachment);
    }

    public function writer(?string $syntax = null): EInvoiceWriter
    {
        $syntax = $this->syntax($syntax);
        $class = (string) (((array) $this->config()->get('syntaxes'))[$syntax]['writer'] ?? '');
        $writer = Injector::inst()->create($class);
        if (!$writer instanceof EInvoiceWriter) {
            throw new InvalidArgumentException($class . ' is not an e-invoice writer.');
        }

        return $writer;
    }

    /**
     * "INV-2026-00001.xml", "INV-2026-00001-nlcius.xml" for a syntax that isn't the default.
     */
    public function fileName(ShopInvoice|ShopCreditMemo $document, ?string $syntax = null): string
    {
        $syntax = $this->syntax($syntax);
        $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($document->Number ?: 'draft')), '-.');
        $suffix = $syntax === (string) $this->config()->get('default_syntax') ? '' : '-' . $syntax;

        return $name . $suffix . '.' . $this->writer($syntax)->extension();
    }

    /**
     * Whether new files have the PDF of the document in them (Settings → Shop → E-invoice). Bookkeeping software shows it.
     */
    public function embedsPdf(): bool
    {
        $config = SiteConfig::current_site_config();

        return !$config->hasField('EInvoiceEmbedPdf') || (bool) $config->getField('EInvoiceEmbedPdf');
    }

    private function pdf(ShopInvoice|ShopCreditMemo $document, EInvoice $invoice): ?Attachment
    {
        try {
            $pdf = $document->PdfData();
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('E-invoice, %s: the PDF could not be embedded', $document->Number),
                ['exception' => $e]
            );

            return null;
        }
        $title = ShopInvoice::withLocale((string) $document->Locale, static fn (): string => $document instanceof ShopCreditMemo
            ? _t('SilverShop\\Invoicing\\Document.CREDITMEMO_TITLE', 'Credit Memo')
            : _t('SilverShop\\Invoicing\\Document.INVOICE_TITLE', 'Invoice'));

        return new Attachment($invoice->number, $document->PdfFileName(), 'application/pdf', $pdf, $title . ' ' . $invoice->number);
    }
}
