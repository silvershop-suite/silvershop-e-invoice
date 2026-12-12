<?php

namespace SilverShop\EInvoice\Model;

/**
 * An address (BG-5, BG-8, BG-15). The street line has the house number in it, as EN 16931 has no field of its own for it.
 */
final class PostalAddress
{
    public function __construct(
        public readonly string $street = '',
        public readonly string $additional = '',
        public readonly string $city = '',
        public readonly string $postalCode = '',
        public readonly string $subdivision = '',
        public readonly string $country = '',
        public readonly string $line = '',
    ) {
    }

    /**
     * Whether it has a street, a city and a postal code, which some countries ask for (the Netherlands: NL-R-002, BR-NL-3).
     */
    public function isComplete(): bool
    {
        return $this->street !== '' && $this->city !== '' && $this->postalCode !== '' && $this->country !== '';
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param ?array<string, mixed> $data
     */
    public static function fromArray(?array $data): ?self
    {
        if (!$data) {
            return null;
        }
        $values = [];
        foreach (array_keys(get_class_vars(self::class)) as $name) {
            $values[$name] = (string) ($data[$name] ?? '');
        }

        return new self(...$values);
    }
}
