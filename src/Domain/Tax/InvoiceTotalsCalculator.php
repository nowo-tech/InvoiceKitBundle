<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Tax;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Exception\AmountOverflowException;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;

use function in_array;
use function ksort;
use function usort;

/**
 * The one pure totals calculator (contract §12, FR-007), integer minor units only:
 *
 * - line base = round(qty × price × (1 − pct)) with a percent discount, round(qty × price) − amount with an amount
 *   discount, round(qty × price) without; rounded once per line, half away from zero;
 * - per tax group (category, VAT rate, recargo rate, exemption): base = Σ line bases, tax = round(base × rate),
 *   recargo = round(base × recargo rate) — never per line;
 * - withholding = round(Σ bases of the lines subject to it × rate), once per invoice;
 * - total = Σ bases + Σ taxes + Σ recargo − withholding.
 *
 * EUR counter-values (a non-euro invoice of a Spanish issuer): per group, `round(x × 10^(8 − exponent) / rate_e6)`,
 * summed; the withholding converted once. Stateless.
 */
final class InvoiceTotalsCalculator
{
    /**
     * The totals of the lines.
     *
     * @param list<LineInput> $lines
     *
     * @throws AmountOverflowException
     */
    public static function compute(array $lines, ?Percent $withholding = null): InvoiceTotals
    {
        $bases   = [];
        $groups  = [];
        $subject = 0;
        foreach ($lines as $line) {
            $base    = self::lineBase($line);
            $bases[] = $base;
            $key     = $line->groupKey();
            $groups[$key] ??= ['line' => $line, 'base' => 0];
            $groups[$key]['base'] = Rounding::add($groups[$key]['base'], $base);
            if ($line->subjectToWithholding) {
                $subject = Rounding::add($subject, $base);
            }
        }
        ksort($groups);
        $net       = 0;
        $tax       = 0;
        $surcharge = 0;
        $totals    = [];
        foreach ($groups as $key => $group) {
            $line      = $group['line'];
            $groupTax  = Rounding::mulDiv($group['base'], $line->taxRateE4, Percent::HUNDRED);
            $groupRe   = Rounding::mulDiv($group['base'], $line->surchargeRateE4, Percent::HUNDRED);
            $totals[]  = new TaxGroupTotal((string) $key, $line->category, $line->taxRateE4, $line->surchargeRateE4, $line->exemptionCode, $group['base'], $groupTax, $groupRe);
            $net       = Rounding::add($net, $group['base']);
            $tax       = Rounding::add($tax, $groupTax);
            $surcharge = Rounding::add($surcharge, $groupRe);
        }
        usort($totals, TaxGroupTotal::compare(...));
        $held  = $withholding instanceof Percent ? Rounding::mulDiv($subject, $withholding->e4, Percent::HUNDRED) : 0;
        $total = Rounding::add(Rounding::add(Rounding::add($net, $tax), $surcharge), -$held);

        return new InvoiceTotals($bases, $totals, $net, $tax, $surcharge, $withholding?->e4, $held, $total);
    }

    /**
     * The rounded base of one line.
     *
     * @throws AmountOverflowException
     */
    public static function lineBase(LineInput $line): int
    {
        $gross = Rounding::mul($line->quantityE4, $line->unitPriceMinor);
        if ($line->discountPercentE4 !== null) {
            return Rounding::mulDiv($gross, Percent::HUNDRED - $line->discountPercentE4, 10_000 * Percent::HUNDRED);
        }

        return Rounding::add(Rounding::mulDiv($gross, 1, 10_000), -($line->discountMinor ?? 0));
    }

    /**
     * The totals with their EUR counter-values at `$perEurE6` units per euro, for a currency of `$exponent` decimals.
     *
     * @throws AmountOverflowException
     * @throws InvalidArgumentException a rate ≤ 0 or an exponent other than 0, 2 or 3
     */
    public static function withEur(InvoiceTotals $totals, int $exponent, int $perEurE6): InvoiceTotals
    {
        if ($perEurE6 <= 0 || (!in_array($exponent, [0, 2, 3], true))) {
            throw new InvalidArgumentException('A rate is positive and an exponent is 0, 2 or 3.');
        }
        $scale     = 10 ** (8 - $exponent);
        $groups    = [];
        $net       = 0;
        $tax       = 0;
        $surcharge = 0;
        foreach ($totals->groups as $group) {
            $b         = Rounding::mulDiv($group->baseMinor, $scale, $perEurE6);
            $t         = Rounding::mulDiv($group->taxMinor, $scale, $perEurE6);
            $s         = Rounding::mulDiv($group->surchargeMinor, $scale, $perEurE6);
            $groups[]  = $group->withEur($b, $t, $s);
            $net       = Rounding::add($net, $b);
            $tax       = Rounding::add($tax, $t);
            $surcharge = Rounding::add($surcharge, $s);
        }
        $held = Rounding::mulDiv($totals->withholdingMinor, $scale, $perEurE6);

        return new InvoiceTotals($totals->lineBases, $groups, $totals->netMinor, $totals->taxMinor, $totals->surchargeMinor, $totals->withholdingRateE4, $totals->withholdingMinor, $totals->totalMinor, $net, $tax, $surcharge, Rounding::add(Rounding::add(Rounding::add($net, $tax), $surcharge), -$held));
    }
}
