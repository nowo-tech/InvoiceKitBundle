<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

/**
 * The totals of one series (D-20261129-24): its key, its label (the current catalogue label, else the label snapshot
 * of its latest document), the document count and the totals per currency (never summed across currencies).
 */
final readonly class InvoiceSeriesTotals
{
    /**
     * @param list<SeriesCurrencyTotals> $perCurrency ordered by currency
     */
    public function __construct(public string $seriesKey, public string $seriesLabel, public int $count, public array $perCurrency)
    {
    }
}
