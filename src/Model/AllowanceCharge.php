<?php

namespace SilverShop\EInvoice\Model;

/**
 * A document level allowance (BG-20, such as a discount) or charge (BG-21, such as shipping). One for each VAT category and rate:
 * a discount or shipping cost over goods at two rates is two of them.
 */
final class AllowanceCharge
{
    /**
     * @param int $amount without VAT, in cents, never below zero
     * @param ?string $reasonCode UNCL5189 for an allowance (95 is a discount), UNCL7161 for a charge (FC is freight)
     */
    public function __construct(
        public readonly bool $isCharge,
        public readonly int $amount,
        public readonly string $reason,
        public readonly string $category,
        public readonly string $rate,
        public readonly ?string $reasonCode = null,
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
            (bool) $data['isCharge'],
            (int) $data['amount'],
            (string) $data['reason'],
            (string) $data['category'],
            (string) $data['rate'],
            isset($data['reasonCode']) ? (string) $data['reasonCode'] : null,
        );
    }
}
