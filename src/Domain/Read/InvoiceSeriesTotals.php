<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

/**
 * The totals of one series in one currency (D-20261129-24): the series key, its latest label snapshot, the count and
 * Σ net / tax / total (minor units).
 */
final readonly class InvoiceSeriesTotals
{
    /**
     * Wires the row.
     */
    public function __construct(public string $seriesKey, public string $label, public string $currency, public int $count, public int $netMinor, public int $taxMinor, public int $totalMinor)
    {
    }
}
