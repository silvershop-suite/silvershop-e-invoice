<?php

namespace SilverShop\EInvoice\Model;

/**
 * The VAT of one category and rate (BG-23): the same numbers as the VAT table of the PDF.
 */
final class VatBreakdown
{
    /**
     * @param string $rate a percentage, "0" for every category but S
     * @param int $taxableAmount BT-116, in cents
     * @param int $taxAmount BT-117, in cents
     * @param ?string $exemptionCode BT-121, the VATEX code (VATEX-EU-IC, VATEX-EU-F …)
     * @param ?string $exemptionReason BT-120, the text
     */
    public function __construct(
        public readonly string $category,
        public readonly string $rate,
        public readonly int $taxableAmount,
        public readonly int $taxAmount,
        public readonly ?string $exemptionCode = null,
        public readonly ?string $exemptionReason = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['category'],
            (string) $data['rate'],
            (int) $data['taxableAmount'],
            (int) $data['taxAmount'],
            isset($data['exemptionCode']) ? (string) $data['exemptionCode'] : null,
            isset($data['exemptionReason']) ? (string) $data['exemptionReason'] : null,
        );
    }
}
