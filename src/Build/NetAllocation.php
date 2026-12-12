<?php

namespace SilverShop\EInvoice\Build;

/**
 * Divides the amount without VAT of a VAT group, as the VAT table of the document has it, over the lines, discounts and costs
 * of that group, in proportion to their amounts. The parts are whole cents and add up to the group exactly.
 *
 * Why: a shop with prices with VAT rounds the VAT once per rate (or per line) on the document. The e-invoice has an amount
 * without VAT for each line (BT-131), each discount (BT-92) and each cost (BT-99), and EN 16931 wants them to add up to the
 * taxable amount of the rate (BR-S-08, BR-CO-10, BR-CO-13). Dividing the table's amount, rather than rounding each line on its own,
 * keeps the VAT of the e-invoice that of the PDF to the cent. Each part is less than a cent from its exact share.
 */
final class NetAllocation
{
    /**
     * @param int $target what the parts add up to, in cents
     * @param array<string, float> $parts key => amount (with or without VAT: only the proportions count), below zero for a
     *     discount
     * @return array<string, int> key => cents
     */
    public static function allocate(int $target, array $parts): array
    {
        if (!$parts) {
            return [];
        }
        $sum = array_sum($parts);
        if (abs($sum) < 0.0000001) {
            // Nothing to divide by: the biggest part takes it.
            $result = array_map(static fn (): int => 0, $parts);
            $sizes = array_map('abs', $parts);
            arsort($sizes);
            $result[(string) array_key_first($sizes)] = $target;

            return $result;
        }

        $exact = [];
        foreach ($parts as $key => $amount) {
            $exact[$key] = round($amount / $sum * $target, 6);
        }
        $result = array_map(static fn (float $each): int => (int) floor($each), $exact);
        $left = $target - array_sum($result);
        $remainders = [];
        foreach ($exact as $key => $each) {
            $remainders[$key] = $each - $result[$key];
        }
        arsort($remainders);
        foreach (array_slice(array_keys($remainders), 0, max(0, $left)) as $key) {
            $result[$key]++;
        }

        return $result;
    }
}
