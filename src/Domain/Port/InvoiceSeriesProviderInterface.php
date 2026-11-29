<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The series catalogue of a tenant per document type (contract §5.1, Q-IK-2). Read-only: the kit owns the counters.
 * Default: one series `default` per type on `series.defaults`. Asked on every call; keep nothing per tenant.
 */
interface InvoiceSeriesProviderInterface
{
    /**
     * The active series of the type (empty = the kit's default series for that type).
     *
     * @return list<InvoiceSeries>
     */
    public function seriesFor(TenantRef $tenant, DocumentType $type): array;

    /**
     * The key of the default series of the type; null or unknown = the first series.
     */
    public function defaultSeriesKey(TenantRef $tenant, DocumentType $type): ?string;
}
