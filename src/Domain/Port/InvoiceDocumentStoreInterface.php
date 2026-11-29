<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * Where the issued PDFs live (Q-IK-19): a database blob by default (`<prefix>invoice_document`, insert-only). `put()`
 * runs inside the kit's "store document" write unit: a database store joins it, any other store must be idempotent per
 * invoice (the unit may be replayed).
 */
interface InvoiceDocumentStoreInterface
{
    /**
     * Stores the PDF of an invoice once (a second call for the same invoice keeps the first bytes).
     */
    public function put(TenantRef $tenant, string $invoiceId, RenderedPdf $pdf, string $locale): void;

    /**
     * The stored bytes, or null when none.
     */
    public function get(TenantRef $tenant, string $invoiceId): ?string;

    /**
     * Deletes the stored PDF of an invoice after its retention period (Q-IK-18; the invoice keeps the hash). Called by
     * the redaction command only (a later release); nothing when none is stored.
     */
    public function remove(TenantRef $tenant, string $invoiceId): void;
}
