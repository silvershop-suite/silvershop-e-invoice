<?php

namespace SilverShop\EInvoice\Model;

/**
 * An invoice or credit note as the European standard for e-invoices describes it (EN 16931), without a syntax: a writer turns
 * it into UBL (Peppol BIS Billing 3.0, NLCIUS), and later CII (Factur-X, ZUGFeRD, XRechnung) can be written from the same model.
 *
 * Amounts are whole cents (the smallest unit of the currency, `decimals` places). It is made once from an issued document
 * ({@link \SilverShop\EInvoice\Build\EInvoiceBuilder}) and recorded, see {@link \SilverShop\EInvoice\Storage\EInvoiceData}.
 */
final class EInvoice
{
    public const INVOICE = 'invoice';

    public const CREDIT_NOTE = 'credit_note';

    /**
     * @param string $type invoice or credit_note
     * @param string $typeCode BT-3, UNCL1001: 380 invoice, 381 credit note
     * @param string $issueDate BT-2, Y-m-d
     * @param ?string $dueDate BT-9, Y-m-d
     * @param list<string> $notes BT-22, together one note (Peppol allows one)
     * @param ?string $buyerReference BT-10
     * @param ?string $orderReference BT-13, the buyer's purchase order number
     * @param ?string $precedingNumber BT-25, the invoice a credit note corrects
     * @param ?string $precedingDate BT-26
     * @param ?string $paymentTerms BT-20
     * @param list<Line> $lines
     * @param list<AllowanceCharge> $allowanceCharges
     * @param list<VatBreakdown> $vat
     * @param ?string $language the language of the texts (ISO 639-1)
     */
    public function __construct(
        public readonly string $type,
        public readonly string $typeCode,
        public readonly string $number,
        public readonly string $issueDate,
        public readonly string $currency,
        public readonly int $decimals,
        public readonly Party $seller,
        public readonly Party $buyer,
        public readonly array $lines,
        public readonly array $allowanceCharges,
        public readonly array $vat,
        public readonly Totals $totals,
        public readonly ?string $dueDate = null,
        public readonly array $notes = [],
        public readonly ?string $buyerReference = null,
        public readonly ?string $orderReference = null,
        public readonly ?string $precedingNumber = null,
        public readonly ?string $precedingDate = null,
        public readonly ?Delivery $delivery = null,
        public readonly ?PaymentMeans $paymentMeans = null,
        public readonly ?string $paymentTerms = null,
        public readonly ?string $language = null,
    ) {
    }

    public function isCreditNote(): bool
    {
        return $this->type === self::CREDIT_NOTE;
    }

    /**
     * Whether a line, allowance, charge or breakdown has this category.
     */
    public function hasCategory(string $category): bool
    {
        foreach ($this->vat as $breakdown) {
            if ($breakdown->category === $category) {
                return true;
            }
        }

        return false;
    }

    /**
     * An amount in cents as a decimal: 12345 → "123.45".
     */
    public function money(int $cents): string
    {
        if ($this->decimals <= 0) {
            return (string) $cents;
        }
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);
        $unit = 10 ** $this->decimals;

        return $sign . intdiv($cents, $unit) . '.' . str_pad((string) ($cents % $unit), $this->decimals, '0', STR_PAD_LEFT);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = get_object_vars($this);
        $data['seller'] = $this->seller->toArray();
        $data['buyer'] = $this->buyer->toArray();
        $data['lines'] = array_map(static fn (Line $line): array => $line->toArray(), $this->lines);
        $data['allowanceCharges'] = array_map(static fn (AllowanceCharge $each): array => $each->toArray(), $this->allowanceCharges);
        $data['vat'] = array_map(static fn (VatBreakdown $each): array => $each->toArray(), $this->vat);
        $data['totals'] = $this->totals->toArray();
        $data['delivery'] = $this->delivery?->toArray();
        $data['paymentMeans'] = $this->paymentMeans?->toArray();

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $text = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;

        return new self(
            (string) $data['type'],
            (string) $data['typeCode'],
            (string) $data['number'],
            (string) $data['issueDate'],
            (string) $data['currency'],
            (int) $data['decimals'],
            Party::fromArray((array) $data['seller']),
            Party::fromArray((array) $data['buyer']),
            array_values(array_map([Line::class, 'fromArray'], (array) ($data['lines'] ?? []))),
            array_values(array_map([AllowanceCharge::class, 'fromArray'], (array) ($data['allowanceCharges'] ?? []))),
            array_values(array_map([VatBreakdown::class, 'fromArray'], (array) ($data['vat'] ?? []))),
            Totals::fromArray((array) $data['totals']),
            $text('dueDate'),
            array_values(array_map('strval', (array) ($data['notes'] ?? []))),
            $text('buyerReference'),
            $text('orderReference'),
            $text('precedingNumber'),
            $text('precedingDate'),
            Delivery::fromArray($data['delivery'] ?? null),
            PaymentMeans::fromArray($data['paymentMeans'] ?? null),
            $text('paymentTerms'),
            $text('language'),
        );
    }
}
