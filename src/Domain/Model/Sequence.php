<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;

/**
 * A numbering counter (table `<prefix>invoice_sequence`, Q-IK-2): one row per tenant, document type, series and period
 * key (the format rendered with `#` for the counter). `next_value` is moved only by SQL under the row's lock inside the
 * issue unit, so a rolled-back issue returns its number (gapless); `last_issue_date` keeps the numbers chronological
 * (an issue dated before it is refused, INV_013). Mapped for the schema only.
 */
class Sequence
{
    /**
     * Wires the row.
     */
    public function __construct(
        private string $tenantId,
        private string $documentType,
        private string $seriesKey,
        private string $periodKey,
        private int|string $nextValue = 1,
        private ?DateTimeImmutable $lastIssueDate = null,
    ) {
    }

    /** The latest issue date drawn from this counter (the chronology guard). */
    public function getLastIssueDate(): ?DateTimeImmutable
    {
        return $this->lastIssueDate;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The document type. */
    public function getDocumentType(): string
    {
        return $this->documentType;
    }

    /** The series. */
    public function getSeriesKey(): string
    {
        return $this->seriesKey;
    }

    /** The counter's scope. */
    public function getPeriodKey(): string
    {
        return $this->periodKey;
    }

    /** The next value to give. */
    public function getNextValue(): int
    {
        return (int) $this->nextValue;
    }
}
