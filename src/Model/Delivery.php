<?php

namespace SilverShop\EInvoice\Model;

/**
 * Where and when the goods were delivered (BG-13). An intra-Community supply needs the date (BR-IC-11) and the country
 * (BR-IC-12).
 */
final class Delivery
{
    /**
     * @param ?string $date BT-72, Y-m-d
     * @param ?string $name BT-70
     */
    public function __construct(
        public readonly ?string $date = null,
        public readonly ?string $name = null,
        public readonly ?PostalAddress $address = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['date' => $this->date, 'name' => $this->name, 'address' => $this->address?->toArray()];
    }

    /**
     * @param ?array<string, mixed> $data
     */
    public static function fromArray(?array $data): ?self
    {
        if (!$data) {
            return null;
        }

        return new self(
            isset($data['date']) ? (string) $data['date'] : null,
            isset($data['name']) ? (string) $data['name'] : null,
            PostalAddress::fromArray($data['address'] ?? null),
        );
    }
}
