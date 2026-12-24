<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * GDPR (FR-016, contract §19), for the host's export and erasure flows (no permission check: the host decides who may
 * run them). A subject is matched by its customer reference, its e-mails (snapshot e-mail and delivery recipients,
 * case-insensitive on every engine through lower-cased key columns) or its tax ids (comparison key). Issued invoices are kept for a legal obligation (GDPR art. 17.3.b).
 */
interface InvoicePersonalDataInterface
{
    /**
     * The invoices of a subject (snapshot and the deliveries to its e-mails), JSON-ready. A delivery lists only the
     * subject's own addresses (its e-mails and the invoice's snapshot e-mail) and the count of other recipients; each
     * invoice lists its payments with their references (block D).
     *
     * @param list<string> $emails
     * @param list<string> $taxIds
     *
     * @return list<array<string, mixed>>
     */
    public function export(TenantRef $tenant, ?CustomerRef $customer, array $emails = [], array $taxIds = []): array;

    /**
     * Applies an erasure of a subject (same matchers as {@see self::export()}): its drafts deleted (typed customers
     * included), the customer reference forgotten on its issued invoices (the snapshot stays), its e-mails redacted
     * from the delivery recipients.
     *
     * @param list<string> $emails
     * @param list<string> $taxIds
     *
     * @return array{drafts_deleted: int, issued_kept: int, deliveries_redacted: int}
     */
    public function onErasure(TenantRef $tenant, ?CustomerRef $customer, array $emails = [], array $taxIds = []): array;

    /**
     * What the kit holds about a person of the host (an actor): the invoices it created or issued and the sends it made
     * (ids, numbers and dates only), JSON-ready.
     *
     * @return list<array<string, mixed>>
     */
    public function exportActor(TenantRef $tenant, string $actorId): array;

    /**
     * Replaces an actor id by a pseudonym in `created_by`, `issued_by` and the deliveries' `actor_id`; how many rows
     * changed.
     */
    public function onActorErasure(TenantRef $tenant, string $actorId, string $pseudonym): int;
}
