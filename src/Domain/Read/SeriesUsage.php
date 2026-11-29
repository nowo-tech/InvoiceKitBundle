<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

/**
 * A series key that has documents (archived ones included, D-20261129-24), with its label (the current catalogue
 * label, else the latest snapshot) and whether the catalogue still offers it.
 */
final readonly class SeriesUsage
{
    /**
     * Wires the usage.
     */
    public function __construct(public string $seriesKey, public string $seriesLabel, public int $count, public bool $active)
    {
    }
}
