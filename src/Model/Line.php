<?php

namespace SilverShop\EInvoice\Model;

/**
 * A line (BG-25). Amounts are in the smallest unit of the currency (cents).
 */
final class Line
{
    /**
     * @param string $quantity BT-129, as a decimal ("2", "1.375")
     * @param string $unitCode BT-130, UN/ECE recommendation 20 ("C62" is one piece)
     * @param int $netAmount BT-131, without VAT, in cents
     * @param string $netPrice BT-146, the unit price without VAT, as a decimal with up to four decimals
     * @param string $category BT-151, UNCL5305 as Peppol allows it (S, Z, E, AE, K, G, O)
     * @param string $rate BT-152, a percentage ("21", "5.5", "0")
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $quantity,
        public readonly string $unitCode,
        public readonly int $netAmount,
        public readonly string $netPrice,
        public readonly string $category,
        public readonly string $rate,
        public readonly ?string $description = null,
        public readonly ?string $sellerItemId = null,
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
            (string) $data['id'],
            (string) $data['name'],
            (string) $data['quantity'],
            (string) $data['unitCode'],
            (int) $data['netAmount'],
            (string) $data['netPrice'],
            (string) $data['category'],
            (string) $data['rate'],
            isset($data['description']) ? (string) $data['description'] : null,
            isset($data['sellerItemId']) ? (string) $data['sellerItemId'] : null,
        );
    }
}
