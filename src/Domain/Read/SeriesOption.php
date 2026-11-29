<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;

/**
 * A series in the draft's picker (FR-004): the series, whether it is the default and the preview of its next number
 * (approximate: read without a lock, not reserved).
 */
final readonly class SeriesOption
{
    /**
     * Wires the option.
     */
    public function __construct(public InvoiceSeries $series, public bool $default, public string $nextNumber)
    {
    }
}
