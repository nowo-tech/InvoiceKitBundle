<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;

/**
 * Where audit entries go (FR-015): a PSR log line by default; a host sink (the CRM's audit) through `audit.sink`.
 * Called after the commit.
 */
interface InvoiceAuditSinkInterface
{
    /**
     * Records one entry.
     */
    public function record(AuditEntry $entry): void;
}
