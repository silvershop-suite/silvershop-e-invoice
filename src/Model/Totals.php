<?php

namespace SilverShop\EInvoice\Model;

/**
 * The totals (BG-22), in cents. They follow the calculation rules of EN 16931 (BR-CO-10 to BR-CO-16):
 *
 * - taxExclusive = lineNet - allowances + charges (BT-109)
 * - taxInclusive = taxExclusive + tax (BT-112)
 * - payable = taxInclusive - prepaid + rounding (BT-115)
 */
final class Totals
{
    public function __construct(
        public readonly int $lineNet,
        public readonly int $allowances,
        public readonly int $charges,
        public readonly int $taxExclusive,
        public readonly int $tax,
        public readonly int $taxInclusive,
        public readonly int $prepaid,
        public readonly int $rounding,
        public readonly int $payable,
    ) {
    }

    /**
     * @return array<string, int>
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
        $values = [];
        foreach (array_keys(get_class_vars(self::class)) as $name) {
            $values[$name] = (int) ($data[$name] ?? 0);
        }

        return new self(...$values);
    }
}
