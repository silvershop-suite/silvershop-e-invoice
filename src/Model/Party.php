<?php

namespace SilverShop\EInvoice\Model;

/**
 * The seller (BG-4) or the buyer (BG-7).
 */
final class Party
{
    /**
     * @param string $name the legal name (BT-27) or the name of the buyer (BT-44)
     * @param ?string $tradingName BT-28, BT-45
     * @param ?string $vatId BT-31, BT-48, with its country prefix
     * @param ?string $taxRegistrationId the seller's number at the tax office (BT-32), such as a German Steuernummer
     * @param ?Identifier $legalId BT-30, BT-47
     * @param ?Identifier $endpoint the electronic address, BT-34, BT-49
     * @param ?string $legalInfo the seller's additional legal information (BT-33): legal form, share capital, register
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $tradingName = null,
        public readonly ?PostalAddress $address = null,
        public readonly ?string $vatId = null,
        public readonly ?string $taxRegistrationId = null,
        public readonly ?Identifier $legalId = null,
        public readonly ?Identifier $endpoint = null,
        public readonly ?string $legalInfo = null,
        public readonly ?string $contactName = null,
        public readonly ?string $phone = null,
        public readonly ?string $email = null,
    ) {
    }

    /**
     * The country of the party: of its address, else of its VAT number.
     */
    public function country(): string
    {
        $country = $this->address->country ?? '';
        if ($country === '' && $this->vatId) {
            $country = strtoupper(substr($this->vatId, 0, 2));
        }

        return $country === 'EL' ? 'GR' : $country;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = get_object_vars($this);
        $data['address'] = $this->address?->toArray();
        $data['legalId'] = $this->legalId?->toArray();
        $data['endpoint'] = $this->endpoint?->toArray();

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $text = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;

        return new self(
            (string) ($data['name'] ?? ''),
            $text('tradingName'),
            PostalAddress::fromArray($data['address'] ?? null),
            $text('vatId'),
            $text('taxRegistrationId'),
            Identifier::fromArray($data['legalId'] ?? null),
            Identifier::fromArray($data['endpoint'] ?? null),
            $text('legalInfo'),
            $text('contactName'),
            $text('phone'),
            $text('email'),
        );
    }
}
