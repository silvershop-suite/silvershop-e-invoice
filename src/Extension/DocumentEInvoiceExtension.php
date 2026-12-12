<?php

namespace SilverShop\EInvoice\Extension;

use LeKoala\CmsActions\CustomLink;
use SilverShop\EInvoice\Build\EInvoiceBuilder;
use SilverShop\EInvoice\Check\EInvoiceCheck;
use SilverShop\EInvoice\EInvoiceService;
use SilverShop\EInvoice\NotAvailableException;
use SilverShop\EInvoice\Storage\EInvoiceData;
use SilverShop\EInvoice\Storage\EInvoiceFile;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverStripe\Control\Director;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\SiteConfig\SiteConfig;
use Throwable;

/**
 * On an invoice and a credit memo of silvershop-suite/invoicing: records the e-invoice data when the document is issued, adds
 * "Download e-invoice" to an issued document in the CMS with what the e-invoice still lacks, and attaches the XML to the email of
 * the document to a business customer when the shop wants that (Settings → Shop → E-invoice).
 *
 * @extends Extension<ShopInvoice|ShopCreditMemo>
 */
class DocumentEInvoiceExtension extends Extension
{
    protected function onAfterIssue(): void
    {
        EInvoiceService::singleton()->recordAtIssue($this->getOwner());
    }

    /**
     * The XML next to the PDF, when the shop has it on.
     */
    protected function updateDocumentEmail(Email $email): void
    {
        $document = $this->getOwner();
        // Only for a business customer: a consumer's bookkeeping doesn't read it.
        if (!SiteConfig::current_site_config()->getField('EInvoiceAttachToEmail') || !$document->IsBusinessBuyer()) {
            return;
        }
        $service = EInvoiceService::singleton();
        try {
            $email->addAttachmentFromData(
                $service->xml($document, null, 'email'),
                $service->fileName($document),
                $service->writer()->mimeType()
            );
        } catch (NotAvailableException $e) {
            return;
        }
    }

    /**
     * Where the e-invoice of the document is downloaded. Empty for a draft.
     */
    public function EInvoiceURL(?string $syntax = null): string
    {
        $document = $this->getOwner();
        $segment = (string) $document->config()->get('document_url_segment');
        if (!$document->isIssued() || $segment === '') {
            return '';
        }

        return Director::absoluteURL('einvoice/' . $segment . '/' . $document->ID) . ($syntax ? '?syntax=' . rawurlencode($syntax) : '');
    }

    protected function updateDocumentCMSFields(FieldList $fields): void
    {
        $document = $this->getOwner();
        if (!$document->isIssued()) {
            return;
        }
        $reason = EInvoiceBuilder::unavailableReason($document);
        $service = EInvoiceService::singleton();
        $syntax = $service->syntax();
        $summary = ReadonlyField::create(
            'SummaryEInvoice',
            _t(self::class . '.EINVOICE', 'E-invoice'),
            $reason ?? $this->summary($document, $syntax)
        );
        $messages = [];
        if ($reason === null) {
            try {
                $recorded = EInvoiceData::of($document);
                // Only read here: opening a document records nothing.
                $invoice = $recorded ? $recorded->invoice() : Injector::inst()->get(EInvoiceBuilder::class)->build($document);
                $messages = EInvoiceCheck::warnings($invoice, $syntax);
            } catch (Throwable $e) {
                $messages = [];
            }
        }
        if ($fields->dataFieldByName('SummaryFrozen')) {
            $fields->insertAfter('SummaryFrozen', $summary);
        } else {
            $fields->addFieldToTab('Root.Main', $summary);
        }
        foreach ($messages as $i => $message) {
            $fields->insertAfter('SummaryEInvoice', LiteralField::create(
                'EInvoiceCheck' . $i,
                '<p class="message warning">' . Convert::raw2xml($message) . '</p>'
            ));
        }
    }

    protected function updateDocumentCMSActions(FieldList $actions): void
    {
        $document = $this->getOwner();
        if (!$document->isIssued() || EInvoiceBuilder::unavailableReason($document) !== null) {
            return;
        }
        $actions->push(
            CustomLink::create('downloadEInvoice', _t(self::class . '.DOWNLOAD', 'Download e-invoice (UBL)'), $this->EInvoiceURL())
                ->setButtonIcon('down-circled')
                ->setNewWindow(true)
        );
    }

    /**
     * For staff: which syntax, and whether the file is kept yet.
     */
    private function summary(ShopInvoice|ShopCreditMemo $document, string $syntax): string
    {
        $service = EInvoiceService::singleton();
        $title = $service->syntaxes()[$syntax] ?? $syntax;
        $file = EInvoiceFile::of($document, $syntax);
        $recorded = EInvoiceData::of($document);
        if ($file) {
            return _t(self::class . '.KEPT', '{syntax}. Kept since {date} ({reason}), SHA-256 {checksum}.', [
                'syntax' => $title,
                'date' => DBDatetime::create()->setValue($file->Created)->Nice(),
                'reason' => $this->reasonLabel((string) $file->Reason),
                'checksum' => $file->Checksum,
            ]);
        }

        return $recorded && $recorded->AtIssue
            ? _t(
                self::class . '.RECORDED',
                '{syntax}. Its data was recorded when it was issued; the file is made the first time it is downloaded, emailed, '
                . 'exported or sent.',
                ['syntax' => $title]
            )
            : _t(
                self::class . '.NOT_YET',
                '{syntax}. Made the first time it is downloaded, emailed, exported or sent, with the details of the shop as they '
                . 'are then.',
                ['syntax' => $title]
            );
    }

    private function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'email' => _t(self::class . '.REASON_EMAIL', 'emailed'),
            'export' => _t(self::class . '.REASON_EXPORT', 'exported'),
            'peppol' => _t(self::class . '.REASON_PEPPOL', 'sent through Peppol'),
            default => _t(self::class . '.REASON_DOWNLOAD', 'downloaded'),
        };
    }
}
