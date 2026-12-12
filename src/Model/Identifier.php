<?php

namespace SilverShop\EInvoice\Model;

/**
 * An identifier with its scheme: an electronic address (BT-34, BT-49, scheme from the Peppol EAS code list, such as 0208 for a
 * Belgian enterprise number) or a legal registration identifier (BT-30, BT-47, scheme from ISO 6523, such as 0106 for a Dutch KVK
 * number). The scheme can be empty for a registration number that has none (a German HRB number).
 */
final class Identifier
{
    public function __construct(
        public readonly string $value,
        public readonly ?string $scheme = null
    ) {
    }

    /**
     * "0208:0123456749", the form of a Peppol participant identifier without its scheme prefix.
     */
    public function participant(): string
    {
        return ($this->scheme !== null && $this->scheme !== '' ? $this->scheme . ':' : '') . $this->value;
    }

    /**
     * From "0208:0123456749" or "iso6523-actorid-upis::0208:0123456749". Null when it isn't one.
     */
    public static function parse(?string $text): ?self
    {
        $text = trim((string) $text);
        $text = (string) preg_replace('/^iso6523-actorid-upis::/i', '', $text);
        if (!preg_match('/^([0-9]{4}):(\S+)$/', $text, $match)) {
            return null;
        }

        return new self($match[2], $match[1]);
    }

    /**
     * @return array{value: string, scheme: ?string}
     */
    public function toArray(): array
    {
        return ['value' => $this->value, 'scheme' => $this->scheme];
    }

    /**
     * @param ?array<string, mixed> $data
     */
    public static function fromArray(?array $data): ?self
    {
        return $data ? new self((string) $data['value'], isset($data['scheme']) ? (string) $data['scheme'] : null) : null;
    }
}
