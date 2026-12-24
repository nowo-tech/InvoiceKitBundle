<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Port;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentOrigin;
use Nowo\InvoiceKitBundle\Domain\Model\IdempotencyRecord;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceDelivery;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceLine;
use Nowo\InvoiceKitBundle\Domain\Model\InvoicePayment;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceReminder;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceSettings;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceTaxGroup;
use Nowo\InvoiceKitBundle\Domain\Model\IssuerRecord;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceFilter;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The kit's persistence (Doctrine in Infrastructure). Every query names the tenant and every row read back is re-checked
 * byte for byte (`===`) against it; locks are `SELECT … FOR UPDATE` inside the caller's write unit.
 */
interface InvoiceStoreInterface
{
    /**
     * Schedules a new row.
     */
    public function add(object $entity): void;

    /**
     * Schedules a row's removal.
     */
    public function remove(object $entity): void;

    /**
     * Flushes the kit's pending changes (inside the write unit).
     */
    public function flush(): void;

    /**
     * One invoice of the tenant, locked `FOR UPDATE` when `$lock`; null when missing or another tenant's.
     */
    public function invoice(TenantRef $tenant, string $id, bool $lock = false): ?Invoice;

    /**
     * The lines of an invoice, by position.
     *
     * @return list<InvoiceLine>
     */
    public function lines(TenantRef $tenant, string $invoiceId): array;

    /**
     * The lines of several invoices, keyed by invoice id.
     *
     * @param list<string> $invoiceIds
     *
     * @return array<string, list<InvoiceLine>>
     */
    public function linesOf(TenantRef $tenant, array $invoiceIds): array;

    /**
     * Deletes the lines of a draft (the caller holds its lock).
     */
    public function deleteLines(TenantRef $tenant, string $invoiceId): void;

    /**
     * The frozen tax groups of an issued invoice, by key.
     *
     * @return list<InvoiceTaxGroup>
     */
    public function taxGroups(TenantRef $tenant, string $invoiceId): array;

    /**
     * The sends of an invoice, newest first.
     *
     * @return list<InvoiceDelivery>
     */
    public function deliveries(TenantRef $tenant, string $invoiceId): array;

    /**
     * Draws the next counter value of a scope under its row lock (insert-if-absent, `FOR UPDATE`) for an issue on
     * `$issueDate`: null when the scope's last issue date is later (chronology guard; nothing changed), else the value,
     * with `next_value` incremented and `last_issue_date` set.
     */
    public function nextValue(TenantRef $tenant, DocumentType $type, string $series, string $scope, DateImmutable $issueDate): ?int;

    /**
     * The next counter value of a scope without a lock (preview; 1 when the scope has no row yet).
     */
    public function peekValue(TenantRef $tenant, DocumentType $type, string $series, string $scope): int;

    /**
     * Whether the tenant already has an invoice with this number (exact).
     */
    public function numberTaken(TenantRef $tenant, string $number): bool;

    /**
     * One page of the list and the total count.
     *
     * @return array{items: list<Invoice>, total: int}
     */
    public function search(TenantRef $tenant, InvoiceListQuery $query, DateImmutable $today): array;

    /**
     * The invoices of a customer reference (any lifecycle; at most 1000, newest first).
     *
     * @return list<Invoice>
     */
    public function byCustomer(TenantRef $tenant, CustomerRef $customer): array;

    /**
     * The rectifying invoices of an original (drafts included; at most 500, oldest first; no lock).
     *
     * @return list<Invoice>
     */
    public function rectifyingOf(TenantRef $tenant, string $originalId): array;

    /**
     * The invoices made from a source (any lifecycle).
     *
     * @return list<Invoice>
     */
    public function bySource(TenantRef $tenant, SourceRef $source): array;

    /**
     * The totals by series and currency of the filtered documents (one grouped query; drafts excluded when the filter
     * names no lifecycle), rows of series key, currency, count and sums.
     *
     * @return list<array{series: string, currency: string, count: int, net: int, tax: int, surcharge: int, withholding: int, total: int}>
     */
    public function totalsBySeries(TenantRef $tenant, InvoiceFilter $filter, DateImmutable $today): array;

    /**
     * Every series key of a type with documents: the count and the label snapshot of its latest document.
     *
     * @return list<array{series: string, label: string, count: int}>
     */
    public function seriesInUse(TenantRef $tenant, DocumentType $type): array;

    /**
     * Issued invoices whose document failed, or is pending since before `$staleBefore` (oldest first), as tenant and
     * id pairs.
     *
     * @return list<array{tenant: string, id: string}>
     */
    public function pendingDocuments(?TenantRef $tenant, DateTimeImmutable $staleBefore, int $limit): array;

    /**
     * The tenant's settings row, locked when `$lock`.
     */
    public function settings(TenantRef $tenant, bool $lock = false): ?InvoiceSettings;

    /**
     * The tenant's kit-stored issuer, locked when `$lock`.
     */
    public function issuer(TenantRef $tenant, bool $lock = false): ?IssuerRecord;

    /**
     * The sends of the tenant to any of the e-mail keys (exact match on the recipients' keys: `Text::emailKey()`, NFC
     * and lower case; the plain lower-cased form matches what 0.1.0 stored).
     *
     * @param list<string> $emails
     *
     * @return list<InvoiceDelivery>
     */
    public function deliveriesTo(TenantRef $tenant, array $emails): array;

    /**
     * The invoices an actor created or issued, the sends it made and the payments it recorded or voided (block D).
     *
     * @return array{invoices: list<Invoice>, deliveries: list<InvoiceDelivery>, payments: list<InvoicePayment>}
     */
    public function byActor(TenantRef $tenant, string $actorId): array;

    /**
     * Replaces an actor id by a pseudonym in `created_by`, `issued_by`, the deliveries' `actor_id` and the payments'
     * `actor_id` / `voided_by` (SQL); rows changed.
     */
    public function replaceActor(TenantRef $tenant, string $actorId, string $pseudonym): int;

    /**
     * The invoices of a subject: by customer reference, snapshot e-mail keys (`Text::emailKey()`) or tax id keys (exact).
     *
     * @param list<string> $emails
     * @param list<string> $taxIdKeys
     *
     * @return list<Invoice>
     */
    public function forSubject(TenantRef $tenant, ?CustomerRef $customer, array $emails, array $taxIdKeys): array;

    /**
     * One payment of the tenant, re-read from the database (no lock); null when missing or another tenant's (block D).
     */
    public function payment(TenantRef $tenant, string $id): ?InvoicePayment;

    /**
     * The tenant's payment with this idempotency key in the origin's namespace (manual keys and gateway keys never
     * meet), re-read from the database (a plain read, never a lock; block D).
     */
    public function paymentByKey(TenantRef $tenant, PaymentOrigin $origin, string $key): ?InvoicePayment;

    /**
     * The payments and refunds of an invoice, oldest first (voided ones included; at most 500; block D).
     *
     * @return list<InvoicePayment>
     */
    public function payments(TenantRef $tenant, string $invoiceId): array;

    /**
     * The invoices a reminder is due for (block D2; no lock), by due date then id, at most `$limit`: invoices issued or
     * partially rectified, something outstanding, a stored PDF, not redacted, whose due date is inside the window of
     * their last recorded step ({@see ReminderSettings::dueWindows()}; filtered
     * in the query, so invoices waiting for their next interval never fill the page).
     *
     * @param list<array{0: ?int, 1: ?DateImmutable, 2: DateImmutable}> $windows
     *
     * @return list<Invoice>
     */
    public function reminderCandidates(TenantRef $tenant, array $windows, int $limit): array;

    /**
     * The reminder steps recorded for an invoice (block D2).
     *
     * @return list<InvoiceReminder>
     */
    public function reminders(TenantRef $tenant, string $invoiceId): array;

    /**
     * The count of the tenant's reminders still `pending` that were claimed in `[$from, $before)` (block D2; no lock).
     */
    public function stuckReminders(TenantRef $tenant, DateTimeImmutable $from, DateTimeImmutable $before): int;

    /**
     * A stored API outcome.
     */
    public function idempotency(TenantRef $tenant, string $key, string $operation): ?IdempotencyRecord;

    /**
     * Deletes the stored API outcomes created before `$before`; how many.
     */
    public function purgeIdempotency(DateTimeImmutable $before): int;
}
