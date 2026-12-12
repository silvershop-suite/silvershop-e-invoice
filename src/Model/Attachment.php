<?php

namespace SilverShop\EInvoice\Model;

/**
 * A file embedded in an e-invoice (BG-24), such as the PDF of the document. Not part of the recorded data: it is added when the
 * XML is made.
 */
final class Attachment
{
    public function __construct(
        public readonly string $id,
        public readonly string $fileName,
        public readonly string $mimeType,
        public readonly string $content,
        public readonly ?string $description = null,
    ) {
    }
}
