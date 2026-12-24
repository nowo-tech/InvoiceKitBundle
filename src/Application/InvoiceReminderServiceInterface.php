<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Read\ReminderOutcome;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * Payment reminders (block D2, FR-041; contract §10b), driven by the host's scheduler (the console command
 * `nowo:invoice-kit:reminders:send` or its own job): an explicit tenant, the system actor named in configuration,
 * the feature gate still applies. Off until the tenant enables them in the settings.
 */
interface InvoiceReminderServiceInterface
{
    /**
     * The invoices a reminder is due for on `$today` (the tenant's date), at most `$limit` (1 – 500), by due date.
     *
     * @throws NotAvailableException the gate is off for the tenant
     *
     * @return list<InvoiceId>
     */
    public function dueFor(TenantRef $tenant, DateImmutable $today, int $limit = 100): array;

    /**
     * Sends the reminder due now for one invoice: re-checked under the invoice's row lock (issued or partially
     * rectified, something outstanding, the step not reminded yet), recorded **before** the mail is handed over, so a
     * step is never sent twice. Recipients: those of the invoice's last delivery; none ⇒ `skipped`. No step due ⇒ an
     * outcome without a step, nothing written.
     *
     * @throws NotAvailableException the gate is off, or no such invoice in the tenant
     * @throws UnavailableException INV_009 no mail sender
     */
    public function send(TenantRef $tenant, InvoiceId $invoice): ReminderOutcome;

    /**
     * How many reminders of the tenant stay `pending` longer than `$minutes` (1 – 10080), counting only those claimed
     * in the 7 days before that (a single crash is reported for a week, not by every sweep for ever): the process
     * stopped between the claim and the record (the mail may or may not have left). They are never re-sent (at most
     * once per step); the sweep reports them so someone can check.
     *
     * @throws NotAvailableException the gate is off for the tenant
     */
    public function stuckCount(TenantRef $tenant, int $minutes = 30): int;
}
