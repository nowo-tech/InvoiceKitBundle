<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Tax;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Tax\InvoiceTotalsCalculator;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxGroupTotal;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_sum;
use function mt_rand;
use function mt_srand;

/**
 * SC-003: the totals calculator's invariants over random lines.
 */
final class InvoiceTotalsCalculatorTest extends TestCase
{
    public function testGroupsAreOrderedByRateNumerically(): void
    {
        $totals = InvoiceTotalsCalculator::compute([
            new LineInput(10_000, 100, 40_000),
            new LineInput(10_000, 100, 210_000),
            new LineInput(10_000, 100, 0, TaxCategory::Exempt, exemptionCode: ExemptionCode::E1),
            new LineInput(10_000, 100, 100_000),
            new LineInput(10_000, 100, 210_000, surchargeRateE4: 52_000),
        ]);
        // As text the keys would sort 10 %, 21 %, 4 %; the display order is numeric, the highest rate first.
        self::assertSame([[210_000, 52_000], [210_000, 0], [100_000, 0], [40_000, 0], [0, 0]], array_map(static fn (TaxGroupTotal $g): array => [$g->taxRateE4, $g->surchargeRateE4], $totals->groups));
    }

    public function testExample(): void
    {
        $totals = InvoiceTotalsCalculator::compute([
            new LineInput(15_000, 999, 210_000),                                         // 1.5 × 9.99 = 14.985 → 14.99
            new LineInput(10_000, 1_000, 210_000, discountPercentE4: 100_000),            // 10.00 − 10 % = 9.00
            new LineInput(20_000, 500, 100_000, discountMinor: 100),                       // 10.00 − 1.00 = 9.00
            new LineInput(10_000, 5_000, 0, TaxCategory::Exempt, exemptionCode: ExemptionCode::E1, subjectToWithholding: true),
        ], new Percent(150_000));
        self::assertSame([1499, 900, 900, 5000], $totals->lineBases);
        self::assertCount(3, $totals->groups);
        self::assertSame(8299, $totals->netMinor);
        self::assertSame(90 + 504, $totals->taxMinor); // 9.00 × 10 % + 23.99 × 21 % (5.0379 → 5.04)
        self::assertSame(750, $totals->withholdingMinor);
        self::assertSame(8299 + 594 - 750, $totals->totalMinor);
        self::assertSame(150_000, $totals->withholdingRateE4);
    }

    public function testEurCounterValues(): void
    {
        $totals = InvoiceTotalsCalculator::compute([new LineInput(10_000, 10_000, 210_000)]);
        $eur    = InvoiceTotalsCalculator::withEur($totals, 2, 2_000_000); // 2 units per euro
        self::assertSame(5000, $eur->netEurMinor);
        self::assertSame(1050, $eur->taxEurMinor);
        self::assertSame(6050, $eur->totalEurMinor);
        self::assertSame(1050, $eur->groups[0]->taxEurMinor);
        $jpy = InvoiceTotalsCalculator::withEur(InvoiceTotalsCalculator::compute([new LineInput(10_000, 16_000, 100_000)]), 0, 160_000_000);
        self::assertSame(10_000, $jpy->netEurMinor); // 16000 JPY / 160 = 100.00 EUR
        $kwd = InvoiceTotalsCalculator::withEur(InvoiceTotalsCalculator::compute([new LineInput(10_000, 3_300, 0)]), 3, 330_000);
        self::assertSame(1000, $kwd->netEurMinor);
    }

    public function testEurRefusesBadInput(): void
    {
        $totals = InvoiceTotalsCalculator::compute([]);
        $this->expectException(InvalidArgumentException::class);
        InvoiceTotalsCalculator::withEur($totals, 1, 1);
    }

    public function testEurRefusesZeroRate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        InvoiceTotalsCalculator::withEur(InvoiceTotalsCalculator::compute([]), 2, 0);
    }

    public function testRandomLinesKeepTheInvariants(): void
    {
        mt_srand(268);
        for ($round = 0; $round < 300; ++$round) {
            $lines   = [];
            $negated = [];
            for ($i = 0, $n = mt_rand(1, 8); $i < $n; ++$i) {
                $qty       = mt_rand(1, 50_000_000);
                $price     = mt_rand(-1_000_000, 10_000_000);
                $rate      = [0, 40_000, 100_000, 210_000][mt_rand(0, 3)];
                $re        = [0, 5_000, 14_000, 52_000][mt_rand(0, 3)];
                $pct       = mt_rand(0, 2) === 0 ? mt_rand(0, 1_000_000) : null;
                $amount    = $pct === null && mt_rand(0, 1) === 1 ? mt_rand(0, 1000) : null;
                $held      = mt_rand(0, 1) === 1;
                $lines[]   = new LineInput($qty, $price, $rate, TaxCategory::Standard, $pct, $amount, $re, null, $held, SupplyKind::Goods);
                $negated[] = new LineInput($qty, -$price, $rate, TaxCategory::Standard, $pct, $amount === null ? null : -$amount, $re, null, $held, SupplyKind::Goods);
            }
            $withholding = mt_rand(0, 1) === 1 ? new Percent([70_000, 150_000, 190_000][mt_rand(0, 2)]) : null;
            $totals      = InvoiceTotalsCalculator::compute($lines, $withholding);
            $minus       = InvoiceTotalsCalculator::compute($negated, $withholding);
            $groups      = $totals->groups;
            self::assertSame($totals->netMinor, array_sum($totals->lineBases));
            self::assertSame($totals->netMinor, array_sum(array_map(static fn (TaxGroupTotal $g): int => $g->baseMinor, $groups)));
            self::assertSame($totals->taxMinor, array_sum(array_map(static fn (TaxGroupTotal $g): int => $g->taxMinor, $groups)));
            self::assertSame($totals->surchargeMinor, array_sum(array_map(static fn (TaxGroupTotal $g): int => $g->surchargeMinor, $groups)));
            self::assertSame($totals->netMinor + $totals->taxMinor + $totals->surchargeMinor - $totals->withholdingMinor, $totals->totalMinor);
            self::assertSame(-$totals->totalMinor, $minus->totalMinor);
            self::assertSame(-$totals->taxMinor, $minus->taxMinor);
            foreach ([0, 2, 3] as $exponent) {
                $eur = InvoiceTotalsCalculator::withEur($totals, $exponent, mt_rand(100_000, 200_000_000));
                self::assertIsInt($eur->totalEurMinor);
                $minusEur = InvoiceTotalsCalculator::withEur($minus, $exponent, 1_234_567);
                self::assertSame(-(int) InvoiceTotalsCalculator::withEur($totals, $exponent, 1_234_567)->totalEurMinor, $minusEur->totalEurMinor);
            }
        }
    }

    public function testLineInputRules(): void
    {
        $line = new LineInput(10_000, 100, 210_000);
        self::assertSame('standard:210000:0:', $line->groupKey());
        $exempt = $line->withTax(TaxCategory::Exempt, 0, 0, ExemptionCode::E2);
        self::assertSame('exempt:0:0:E2', $exempt->groupKey());
        $group = new TaxGroupTotal('k', TaxCategory::Exempt, 0, 0, null, 1, 0, 0);
        self::assertSame('E6', $group->qualification());
        self::assertSame('E2', (new TaxGroupTotal('k', TaxCategory::Exempt, 0, 0, ExemptionCode::E2, 1, 0, 0))->qualification());
        self::assertSame('N2', (new TaxGroupTotal('k', TaxCategory::NotSubject, 0, 0, null, 1, 0, 0))->qualification());
        self::assertSame('S1', (new TaxGroupTotal('k', TaxCategory::Standard, 0, 0, null, 1, 0, 0))->qualification());
        $this->expectException(InvalidArgumentException::class);
        new LineInput(10_000, 100, 210_000, discountPercentE4: 1, discountMinor: 1);
    }

    public function testLineInputPercent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new LineInput(10_000, 100, 210_000, discountPercentE4: 2_000_000);
    }
}
