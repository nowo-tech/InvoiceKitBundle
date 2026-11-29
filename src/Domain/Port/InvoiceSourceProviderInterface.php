<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * A source of invoice drafts (tagged `nowo_invoice_kit.source`, autoconfigured): an accepted quote, a won deal. None by
 * default (blank invoices only). The kit has no dependency on the package that owns the sources; the host adapts.
 */
interface InvoiceSourceProviderInterface
{
    /** The service tag. */
    public const TAG = 'nowo_invoice_kit.source';

    /**
     * The source type this provider answers (`crm.quote`).
     */
    public function type(): string;

    /**
     * The source document, or null when missing, hidden or not invoiceable.
     */
    public function document(TenantRef $tenant, SourceRef $source): ?SourceDocument;
}
