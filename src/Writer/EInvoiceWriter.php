<?php

namespace SilverShop\EInvoice\Writer;

use SilverShop\EInvoice\Model\Attachment;
use SilverShop\EInvoice\Model\EInvoice;

/**
 * Writes an {@link EInvoice} in one syntax. UBL is built in ({@link UblWriter}); a CII writer (Factur-X, ZUGFeRD, XRechnung CII)
 * can be added as a class of its own and named in `EInvoiceService.syntaxes`, without a change to the model.
 */
interface EInvoiceWriter
{
    /**
     * @param array<string, mixed> $options the syntax's settings in `EInvoiceService.syntaxes` (customization, profile, omit)
     * @param ?Attachment $attachment a file to embed, such as the PDF of the document
     */
    public function write(EInvoice $invoice, array $options = [], ?Attachment $attachment = null): string;

    public function mimeType(): string;

    public function extension(): string;
}
