<?php

namespace SilverShop\EInvoice\Model;

/**
 * How the buyer pays (BG-16): a credit transfer to the shop's bank account.
 */
final class PaymentMeans
{
    /**
     * @param string $code BT-81, UNCL4461: 58 is a SEPA credit transfer, 30 another credit transfer
     * @param ?string $iban BT-84
     * @param ?string $bic BT-86
     * @param ?string $accountName BT-85
     * @param ?string $paymentId BT-83, what the buyer mentions with the payment: the number of the invoice
     */
    public function __construct(
        public readonly string $code,
        public readonly ?string $iban = null,
        public readonly ?string $bic = null,
        public readonly ?string $accountName = null,
        public readonly ?string $paymentId = null,
    ) {
    }

    /**
     * @return array<string, ?string>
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
        $text = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;

        return new self((string) $data['code'], $text('iban'), $text('bic'), $text('accountName'), $text('paymentId'));
    }
}
