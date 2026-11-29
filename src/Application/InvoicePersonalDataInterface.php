<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * GDPR (FR-016, contract §20), for the host's export and erasure flows (no permission check: the host decides who may
 * run them). Issued invoices are kept for a legal obligation (GDPR art. 17.3.b); erasure deletes the subject's drafts
 * and forgets the customer reference on issued ones (the snapshot stays).
 */
interface InvoicePersonalDataInterface
{
    /**
     * The invoices of a subject (by customer reference, or by snapshot e-mail / tax id), JSON-ready.
     *
     * @param list<string> $emails
     * @param list<string> $taxIds
     *
     * @return list<array<string, mixed>>
     */
    public function export(TenantRef $tenant, ?CustomerRef $customer, array $emails = [], array $taxIds = []): array;

    /**
     * Applies an erasure of a host customer record: its drafts deleted, its reference forgotten on issued invoices.
     *
     * @return array{drafts_deleted: int, issued_kept: int}
     */
    public function onErasure(TenantRef $tenant, CustomerRef $customer): array;
}
