<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;

/**
 * Filters of the totals by series (D-20261129-24): issue date range, series keys (empty: all), lifecycles (empty: every
 * issued state, never drafts) and document type.
 */
final readonly class InvoiceTotalsQuery
{
    /**
     * @param list<string>    $seriesKeys
     * @param list<Lifecycle> $lifecycles
     */
    public function __construct(
        public ?DateImmutable $from = null,
        public ?DateImmutable $to = null,
        public array $seriesKeys = [],
        public array $lifecycles = [],
        public DocumentType $type = DocumentType::Invoice,
    ) {
    }
}
