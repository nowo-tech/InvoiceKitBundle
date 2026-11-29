<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;

use function intdiv;

/**
 * What a source has been invoiced (FR-005, the "Invoiced: x %" box): the source's total, the total of its issued
 * invoices and of its drafts in the source's currency, the remainder, and the invoices.
 */
final readonly class SourceLedgerView
{
    /**
     * @param list<InvoiceView> $invoices
     */
    public function __construct(
        public SourceRef $source,
        public string $currency,
        public int $sourceTotalMinor,
        public int $issuedTotalMinor,
        public int $draftTotalMinor,
        public array $invoices,
    ) {
    }

    /**
     * The amount still to invoice (negative when over-invoiced).
     */
    public function remainingMinor(): int
    {
        return $this->sourceTotalMinor - $this->issuedTotalMinor;
    }

    /**
     * The invoiced share in whole percent (0 when the source total is 0 or less).
     */
    public function percent(): int
    {
        return $this->sourceTotalMinor > 0 ? intdiv($this->issuedTotalMinor * 100, $this->sourceTotalMinor) : 0;
    }
}
