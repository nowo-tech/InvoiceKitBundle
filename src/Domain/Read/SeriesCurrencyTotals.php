<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

/**
 * The totals of one series in one currency (minor units): count, net, tax, recargo and withholding (block B) and
 * total.
 */
final readonly class SeriesCurrencyTotals
{
    /**
     * Wires the totals.
     */
    public function __construct(public string $currency, public int $count, public int $netMinor, public int $taxMinor, public int $surchargeMinor, public int $withholdingMinor, public int $totalMinor)
    {
    }
}
