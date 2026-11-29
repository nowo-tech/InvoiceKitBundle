<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Tax;

/**
 * The totals of an invoice (minor units): each line's rounded base, the tax groups, net (Σ bases), tax, recargo,
 * withholding and total = net + tax + recargo − withholding; EUR counter-values for a non-euro invoice (Q-IK-11).
 */
final readonly class InvoiceTotals
{
    /**
     * @param list<int> $lineBases in line order
     * @param list<TaxGroupTotal> $groups ordered by {@see TaxGroupTotal::compare()} (the highest rate first)
     */
    public function __construct(
        public array $lineBases,
        public array $groups,
        public int $netMinor,
        public int $taxMinor,
        public int $surchargeMinor,
        public ?int $withholdingRateE4,
        public int $withholdingMinor,
        public int $totalMinor,
        public ?int $netEurMinor = null,
        public ?int $taxEurMinor = null,
        public ?int $surchargeEurMinor = null,
        public ?int $totalEurMinor = null,
    ) {
    }
}
