<?php

namespace SilverShop\EInvoice\Build;

use SilverShop\EInvoice\Model\AllowanceCharge;
use SilverShop\EInvoice\Model\EInvoice;
use SilverShop\EInvoice\Model\Line;
use SilverShop\EInvoice\Model\PaymentMeans;
use SilverShop\EInvoice\Model\Totals;
use SilverShop\EInvoice\Model\VatBreakdown;
use SilverShop\EInvoice\NotAvailableException;
use SilverShop\Invoicing\Amount;
use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\DocumentPayment;
use SilverShop\Invoicing\DocumentVat;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tax\AncillaryCosts;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverShop\Model\Order;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Makes the {@link EInvoice} of an issued invoice or credit memo of silvershop-suite/invoicing.
 *
 * The amounts are those of the document's VAT table, to the cent: for each VAT group the amount without VAT is divided over its
 * lines, its part of the discounts and its part of the costs ({@link NetAllocation}), so the e-invoice and the PDF have the same
 * VAT per rate and the same total, and the calculation rules of EN 16931 hold.
 *
 * The VAT categories map onto the subset Peppol allows (UNCL5305: S, Z, E, AE, K, G, O): goods under the margin scheme (invoicing's
 * F) are E with exemption code VATEX-EU-F, the small business scheme is E with the text of the country.
 *
 * An extension can change the data before it is recorded: `updateEInvoiceData(array &$data, $document)`, the array of
 * {@link EInvoice::toArray()}. For example the buyer's purchase order number (orderReference).
 */
class EInvoiceBuilder
{
    use Configurable;
    use Extensible;
    use Injectable;

    /**
     * Where the buyer reference (BT-10, which Peppol needs when there is no purchase order number) comes from: a field of the
     * order. Empty, or empty on the order: the order's reference.
     */
    private static string $buyer_reference_field = '';

    /**
     * The exemption code (VATEX) for the small business scheme per country, where the code list has one.
     *
     * @var array<string, string>
     */
    private static array $small_business_codes = [];

    /**
     * Why no e-invoice can be made of the document, for staff: a draft, or one issued before invoicing 1.3 (its lines were not
     * frozen). Null when it can.
     */
    public static function unavailableReason(ShopInvoice|ShopCreditMemo $document): ?string
    {
        if (!$document->isIssued()) {
            return _t(NotAvailableException::class . '.DRAFT', 'A draft has no e-invoice. Issue it first.');
        }
        if ($document->IsFromBefore13()) {
            return _t(
                NotAvailableException::class . '.BEFORE_13',
                '{number} was issued before invoicing 1.3 and has no frozen line data, so no e-invoice can be made of it.',
                ['number' => $document->Number]
            );
        }

        return null;
    }

    /**
     * @throws NotAvailableException
     */
    public function build(ShopInvoice|ShopCreditMemo $document): EInvoice
    {
        $reason = self::unavailableReason($document);
        if ($reason !== null) {
            throw new NotAvailableException($reason);
        }

        $data = ShopInvoice::withLocale((string) $document->Locale, fn (): array => $this->make($document)->toArray());
        $this->extend('updateEInvoiceData', $data, $document);

        return EInvoice::fromArray($data);
    }

    private function make(ShopInvoice|ShopCreditMemo $document): EInvoice
    {
        $isCredit = $document instanceof ShopCreditMemo;
        $lines = $document->Lines()->toArray();
        $profile = CountryProfile::current();
        $isReversed = $document->isReverseCharged();
        $isOldReversed = $isReversed && !DocumentVat::hasReversedCategory($lines);
        $isSmall = (bool) $document->getField('SmallBusiness');
        $table = DocumentVat::table($lines, $isReversed);
        $groups = DocumentVat::describe($lines);
        $components = DocumentVat::components($lines);

        $nets = [];
        $categories = [];
        $allowanceCharges = [];
        $breakdown = [];
        foreach ($table as $key => [$net, $vat]) {
            $category = $this->categoryOf($key, $groups[$key] ?? null, $isOldReversed, $isSmall, $profile);
            $this->addToBreakdown($breakdown, $category, Amount::cents($net), Amount::cents($vat));
            [$parts, $discountTitles, $hasDiscount] = $this->partsOf($components[$key] ?? [], $lines);
            if (!$parts && Amount::cents($net) !== 0) {
                // The table has an amount that no line explains: show it as it is.
                $parts = ['difference' => 1.0];
            }
            foreach (NetAllocation::allocate(Amount::cents($net), $parts) as $part => $cents) {
                if (str_starts_with($part, 'item-')) {
                    $id = (int) substr($part, 5);
                    $nets[$id] = ($nets[$id] ?? 0) + $cents;
                    $categories[$id] = $category;
                    continue;
                }
                if ($cents === 0) {
                    continue;
                }
                $isCharge = $cents > 0;
                [$reason, $code] = match (true) {
                    // UNCL5189 95: discount.
                    $part === 'discount' => [$discountTitles ?: $this->text('DISCOUNT', 'Discount'), $hasDiscount && !$isCharge ? '95' : null],
                    $part === 'difference' => [$this->text('DIFFERENCE', 'Difference with the total'), null],
                    default => $this->costReason((int) substr($part, 5), $lines),
                };
                $allowanceCharges[] = new AllowanceCharge(
                    isCharge: $isCharge,
                    amount: abs($cents),
                    reason: $reason,
                    category: $category['category'],
                    rate: $category['rate'],
                    // A code of the list of its kind only (UNCL7161 for a charge).
                    reasonCode: $part === 'discount' || $isCharge ? $code : null,
                );
            }
        }

        $einvoiceLines = [];
        $number = 0;
        foreach ($lines as $line) {
            if ($line->Kind !== 'Item') {
                continue;
            }
            $id = (int) $line->ID;
            $category = $categories[$id] ?? $this->categoryOf(
                DocumentVat::groupOf($line),
                DocumentVat::describe([$line])[DocumentVat::groupOf($line)] ?? null,
                $isOldReversed,
                $isSmall,
                $profile
            );
            if (!isset($categories[$id])) {
                // A line that isn't in the table, such as one of 0.00: it still needs a VAT breakdown of its category.
                $this->addToBreakdown($breakdown, $category, 0, 0);
            }
            $einvoiceLines[] = $this->line(++$number, $line, $nets[$id] ?? 0, $category);
        }

        $vat = $this->vatBreakdown($breakdown);
        $lineNet = array_sum(array_map(static fn (Line $line): int => $line->netAmount, $einvoiceLines));
        $allowances = 0;
        $charges = 0;
        foreach ($allowanceCharges as $each) {
            $each->isCharge ? $charges += $each->amount : $allowances += $each->amount;
        }
        $taxExclusive = $lineNet - $allowances + $charges;
        $tax = array_sum(array_map(static fn (VatBreakdown $each): int => $each->taxAmount, $vat));
        $taxInclusive = $taxExclusive + $tax;
        $total = Amount::cents($document->Total);
        $due = $this->due($document, $total);
        $totals = new Totals(
            lineNet: $lineNet,
            allowances: $allowances,
            charges: $charges,
            taxExclusive: $taxExclusive,
            tax: $tax,
            taxInclusive: $taxInclusive,
            prepaid: $total - $due,
            rounding: $total - $taxInclusive,
            payable: $due,
        );

        $parties = Injector::inst()->get(PartyBuilder::class);
        $seller = $parties->seller($document);
        $order = $document->Order();
        $invoice = $isCredit ? $document->Invoice() : $document;
        $hasIntraCommunity = (bool) array_filter($vat, static fn (VatBreakdown $each): bool => $each->category === VatCategory::INTRA_COMMUNITY);
        $issueDate = date('Y-m-d', strtotime((string) $document->Issued));
        $terms = $isCredit ? null : $this->paymentTerms($document, $due);
        $dueDate = !$isCredit && $due > 0 && $document->getField('PayBy') ? date('Y-m-d', strtotime((string) $document->PayBy)) : null;
        if (!$isCredit && $due > 0 && $dueDate === null && $terms === null) {
            // Something is to be paid and the shop has no term: due now (BR-CO-25 asks for a date or terms).
            $dueDate = $issueDate;
        }

        return new EInvoice(
            type: $isCredit ? EInvoice::CREDIT_NOTE : EInvoice::INVOICE,
            typeCode: $isCredit ? '381' : '380',
            number: (string) $document->Number,
            issueDate: $issueDate,
            currency: strtoupper((string) ($document->Currency ?: ($order->exists() ? $order->Currency() : 'EUR'))),
            decimals: Amount::cents(1) === 100 ? 2 : (int) round(log10(max(1, Amount::cents(1)))),
            seller: $seller,
            buyer: $parties->buyer($document),
            lines: $einvoiceLines,
            allowanceCharges: $allowanceCharges,
            vat: $vat,
            totals: $totals,
            dueDate: $dueDate,
            notes: $this->notes($document),
            buyerReference: $this->buyerReference($document, $order),
            precedingNumber: $isCredit ? ($document->OriginalNumber() ?: null) : null,
            precedingDate: $isCredit ? $document->OriginalDate()?->getValue() : null,
            delivery: $parties->delivery($document, $this->deliveryDate($document, $invoice, $hasIntraCommunity, $profile)),
            paymentMeans: $isCredit ? null : $this->paymentMeans($document, $seller->name),
            paymentTerms: $terms,
            language: substr((string) ($document->Locale ?: ''), 0, 2) ?: null,
        );
    }

    /**
     * What a group of the table is made of: each product line (its whole amount), its part of the discounts (one part), and
     * each cost.
     *
     * @param list<array{line: ShopInvoiceLine|ShopCreditMemoLine, amount: float}> $components
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @return array{array<string, float>, string, bool} the parts, the titles of the discounts, whether there is a discount
     */
    private function partsOf(array $components, array $lines): array
    {
        $parts = [];
        $discount = 0.0;
        foreach ($components as $component) {
            $line = $component['line'];
            if ($line->Kind === 'Item') {
                $parts['item-' . $line->ID] = ($parts['item-' . $line->ID] ?? 0.0) + (float) $line->Amount;
                $discount += (float) $line->Amount - $component['amount'];
            } else {
                $parts['cost-' . $line->ID] = ($parts['cost-' . $line->ID] ?? 0.0) + $component['amount'];
            }
        }
        $titles = [];
        $hasDiscount = false;
        if (abs($discount) >= 0.000001) {
            $parts['discount'] = -$discount;
            foreach ($lines as $line) {
                if ($this->isForAllProducts($line)) {
                    $titles[trim((string) $line->Title)] = true;
                    $hasDiscount = $hasDiscount || (float) $line->Amount < 0;
                }
            }
        }

        return [$parts, implode(', ', array_filter(array_keys($titles))), $hasDiscount];
    }

    /**
     * A discount, or a difference of this module that is divided over the products like one (as DocumentVat does).
     */
    private function isForAllProducts(ShopInvoiceLine|ShopCreditMemoLine $line): bool
    {
        return $line->Kind === 'Modifier' && !DocumentVat::isAddedVat($line) && !DocumentVat::isRemovedVat($line)
            && ((float) $line->Amount < 0 || (!$line->OrderModifierID && (float) $line->TaxRate <= 0));
    }

    /**
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @return array{string, ?string}
     */
    private function costReason(int $id, array $lines): array
    {
        foreach ($lines as $line) {
            if ((int) $line->ID === $id) {
                $isShipping = (bool) $line->getField('FollowsGoods')
                    || ($line->OrderModifierID && AncillaryCosts::isAncillary($line->OrderModifier()));

                return [trim((string) $line->Title) ?: $this->text('COSTS', 'Costs'), $isShipping ? 'FC' : null];
            }
        }

        return [$this->text('COSTS', 'Costs'), null];
    }

    /**
     * The category and rate of a VAT group as Peppol has them, with the exemption reason.
     *
     * @param ?array{category: ?string, rate: float, code: ?string, text: ?string} $group
     * @return array{category: string, rate: string, code: ?string, reason: ?string}
     */
    private function categoryOf(string $key, ?array $group, bool $isOldReversed, bool $isSmall, CountryProfile $profile): array
    {
        [$category, $rate] = DocumentVat::parseKey($key);
        $category = $group['category'] ?? $category;
        $none = static fn (string $code, ?string $vatex, ?string $reason): array => [
            'category' => $code, 'rate' => '0', 'code' => $vatex, 'reason' => $reason,
        ];
        if ($isSmall) {
            $codes = (array) $this->config()->get('small_business_codes');

            return $none('E', ($codes[(string) $profile->country()] ?? null) ?: null, VatCategory::smallBusinessText($profile));
        }
        if ($category === null || $category === '') {
            return match (true) {
                $isOldReversed => $none('AE', 'VATEX-EU-AE', DocumentVat::reverseChargeText()),
                $rate > 0 => ['category' => 'S', 'rate' => Numbers::percent($rate), 'code' => null, 'reason' => null],
                $profile->isEu() => $none('Z', null, null),
                default => $none('O', 'VATEX-EU-O', VatCategory::text(VatCategory::OUTSIDE_SCOPE, $profile)),
            };
        }

        return match ($category) {
            VatCategory::STANDARD => $rate > 0
                ? ['category' => 'S', 'rate' => Numbers::percent($rate), 'code' => null, 'reason' => null]
                : $none('Z', null, null),
            VatCategory::ZERO => $none('Z', null, null),
            VatCategory::EXEMPT => $none('E', ($group['code'] ?? null) ?: null, ($group['text'] ?? null) ?: VatCategory::text(VatCategory::EXEMPT, $profile)),
            VatCategory::MARGIN => $none('E', 'VATEX-EU-F', VatCategory::text(VatCategory::MARGIN, $profile)),
            VatCategory::INTRA_COMMUNITY => $none('K', 'VATEX-EU-IC', VatCategory::text(VatCategory::INTRA_COMMUNITY, $profile)),
            VatCategory::REVERSE_CHARGE => $none('AE', 'VATEX-EU-AE', VatCategory::text(VatCategory::REVERSE_CHARGE, $profile)),
            VatCategory::EXPORT => $none('G', 'VATEX-EU-G', VatCategory::text(VatCategory::EXPORT, $profile)),
            VatCategory::OUTSIDE_SCOPE => $none('O', 'VATEX-EU-O', VatCategory::text(VatCategory::OUTSIDE_SCOPE, $profile)),
            default => $none((string) $category, ($group['code'] ?? null) ?: null, ($group['text'] ?? null) ?: null),
        };
    }

    /**
     * @param array<string, array{category: string, rate: string, taxable: int, tax: int, codes: array<string, true>, reasons: array<string, true>}> $breakdown
     * @param array{category: string, rate: string, code: ?string, reason: ?string} $category
     */
    private function addToBreakdown(array &$breakdown, array $category, int $taxable, int $tax): void
    {
        $key = $category['category'] . '|' . $category['rate'];
        $breakdown[$key] ??= ['category' => $category['category'], 'rate' => $category['rate'], 'taxable' => 0, 'tax' => 0,
            'codes' => [], 'reasons' => []];
        $breakdown[$key]['taxable'] += $taxable;
        $breakdown[$key]['tax'] += $tax;
        if ($category['code']) {
            $breakdown[$key]['codes'][$category['code']] = true;
        }
        if ($category['reason']) {
            $breakdown[$key]['reasons'][$category['reason']] = true;
        }
    }

    /**
     * One breakdown per category and rate (EN 16931 allows one for E, K, AE, G and O): reasons of several groups are joined, a
     * code only when they share it.
     *
     * @param array<string, array{category: string, rate: string, taxable: int, tax: int, codes: array<string, true>, reasons: array<string, true>}> $breakdown
     * @return list<VatBreakdown>
     */
    private function vatBreakdown(array $breakdown): array
    {
        $result = [];
        foreach ($breakdown as $each) {
            $hasReason = !in_array($each['category'], ['S', 'Z'], true);
            $codes = array_keys($each['codes']);
            $result[] = new VatBreakdown(
                category: $each['category'],
                rate: $each['rate'],
                taxableAmount: $each['taxable'],
                taxAmount: $each['tax'],
                exemptionCode: $hasReason && count($codes) === 1 ? $codes[0] : null,
                exemptionReason: $hasReason && $each['reasons'] ? implode('; ', array_keys($each['reasons'])) : null,
            );
        }

        return $result;
    }

    /**
     * @param array{category: string, rate: string, code: ?string, reason: ?string} $category
     */
    private function line(int $number, ShopInvoiceLine|ShopCreditMemoLine $line, int $net, array $category): Line
    {
        $quantity = (float) $line->exactQuantity();
        $quantity = $quantity > 0 ? $quantity : 1.0;
        $unitNet = (float) $line->getField('UnitNet');
        $isKnown = $unitNet !== 0.0 || (float) $line->UnitAmount === 0.0;
        $price = $isKnown ? $unitNet : $net / Amount::cents(1) / $quantity;
        // Peppol: quantity × price is the line amount, 0.02 either way (PEPPOL-EN16931-R120).
        if (abs($quantity * round($price, 4) - $net / Amount::cents(1)) > 0.015) {
            $price = $net / Amount::cents(1) / $quantity;
        }
        $details = trim((string) $line->Details);

        return new Line(
            id: (string) $number,
            name: trim((string) $line->Title) ?: $this->text('ITEM', 'Item'),
            quantity: Numbers::quantity($quantity),
            unitCode: UnitCodes::of((string) $line->QuantityText),
            netAmount: $net,
            netPrice: Numbers::price($price, abs($quantity * round($price, 4) - $net / Amount::cents(1)) > 0.015 ? 6 : 4),
            category: $category['category'],
            rate: $category['rate'],
            description: $details !== '' ? $details : null,
            sellerItemId: trim((string) $line->SKU) ?: null,
        );
    }

    /**
     * What is left to pay, as the document says: what it recorded when it was issued. A credit memo of money that was returned
     * is settled.
     */
    private function due(ShopInvoice|ShopCreditMemo $document, int $total): int
    {
        if ($document instanceof ShopCreditMemo) {
            return $document->PaymentStatus === DocumentPayment::REFUNDED ? 0 : $total;
        }

        return max(0, min($total, Amount::cents((float) $document->AmountDue)));
    }

    /**
     * The texts the document prints for the customer, as one note: the shop's note, the reason of a credit memo and what the
     * country asks for on it.
     *
     * @return list<string>
     */
    private function notes(ShopInvoice|ShopCreditMemo $document): array
    {
        $notes = [trim((string) $document->CustomerNote)];
        if ($document instanceof ShopCreditMemo) {
            $notes[] = trim((string) $document->Reason);
            foreach ($document->CountryNotes() as $note) {
                $notes[] = trim((string) $note->Text);
            }
        }

        return array_values(array_unique(array_filter($notes, static fn (string $note): bool => $note !== '')));
    }

    /**
     * The payment terms: the shop's text on how to pay, while something is to be paid, and the terms the country asks for on an
     * invoice to a business (France).
     */
    private function paymentTerms(ShopInvoice $invoice, int $due): ?string
    {
        $terms = [];
        if ($due > 0) {
            $terms[] = trim((string) SiteConfig::current_site_config()->InvoicePaymentText);
        }
        foreach ($invoice->CountryNotes() as $note) {
            $terms[] = trim((string) $note->Text);
        }
        $terms = array_filter($terms, static fn (string $term): bool => $term !== '');

        return $terms ? implode("\n", $terms) : null;
    }

    private function paymentMeans(ShopInvoice $invoice, string $sellerName): ?PaymentMeans
    {
        $config = SiteConfig::current_site_config();
        $text = $config->hasField('BankAccount') ? (string) $config->getField('BankAccount') : '';
        $account = BankAccount::find($text) ?? BankAccount::find((string) $config->InvoicePaymentText);
        if (!$account) {
            return null;
        }
        $isSepa = strtoupper((string) $invoice->Currency) === 'EUR' && in_array(substr($account['iban'], 0, 2), BankAccount::SEPA, true);

        return new PaymentMeans(
            code: $isSepa ? '58' : '30',
            iban: $account['iban'],
            bic: $account['bic'],
            accountName: $sellerName !== '' ? $sellerName : null,
            paymentId: (string) $invoice->Number,
        );
    }

    private function buyerReference(ShopInvoice|ShopCreditMemo $document, Order $order): string
    {
        $field = trim((string) $this->config()->get('buyer_reference_field'));
        $value = $field !== '' && $order->exists() && $order->hasField($field) ? trim((string) $order->getField($field)) : '';
        if ($value === '' && $order->exists()) {
            $value = trim((string) $order->Reference);
        }

        return $value !== '' ? $value : (string) $document->Number;
    }

    /**
     * The date of supply, as the invoice recorded it (a credit memo takes that of its invoice). Written as the delivery date
     * when it was the delivery, when the country prints it always, or for an intra-Community supply, which needs one.
     */
    private function deliveryDate(
        ShopInvoice|ShopCreditMemo $document,
        ShopInvoice|ShopCreditMemo $invoice,
        bool $hasIntraCommunity,
        CountryProfile $profile
    ): ?string {
        if (!$invoice->exists() || !$invoice instanceof ShopInvoice || !$invoice->SupplyDate) {
            return $hasIntraCommunity ? date('Y-m-d', strtotime((string) ($invoice->exists() ? $invoice->Issued : $document->Issued))) : null;
        }
        $isDelivery = $invoice->SupplyDateType !== 'payment';
        if ($isDelivery || $hasIntraCommunity || $profile->showsSupplyDateAlways()) {
            return date('Y-m-d', strtotime((string) $invoice->SupplyDate));
        }

        return null;
    }

    private function text(string $key, string $default): string
    {
        return _t(self::class . '.' . $key, $default);
    }
}
