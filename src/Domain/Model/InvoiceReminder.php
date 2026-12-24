<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\ReminderStatus;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;

/**
 * One reminder step of an invoice (table `<prefix>invoice_reminder`, block D2, FR-041), unique per tenant, invoice and
 * step: step 0 is the reminder before the due date, steps 1… the reminders after it. The row is inserted (pending, or
 * skipped without recipients) in the same unit that claims the step under the invoice's row lock, **before** the mail
 * is handed over, so a retried sweep never sends a step twice; the outcome (sent with the mail reference, or failed)
 * is recorded afterwards. No recipient, subject or body is kept here (the delivery row of kind `reminder` keeps the
 * recipients).
 */
class InvoiceReminder
{
    private DateTimeImmutable $dueOn;

    private string $status;

    private ?string $mailRef = null;

    private ?DateTimeImmutable $sentAt = null;

    /**
     * Wires the row.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $invoiceId,
        private int $step,
        DateImmutable $dueOn,
        ReminderStatus $status,
        private int $recipientCount,
        private DateTimeImmutable $createdAt,
    ) {
        $this->dueOn  = $dueOn->toDateTime();
        $this->status = $status->value;
    }

    /**
     * Records the hand-over: sent with the mail reference, or failed (null).
     */
    public function complete(?string $mailRef, DateTimeImmutable $now): void
    {
        $this->status  = ($mailRef === null ? ReminderStatus::Failed : ReminderStatus::Sent)->value;
        $this->mailRef = $mailRef;
        $this->sentAt  = $mailRef === null ? null : $now;
    }

    /** The id. */
    public function getId(): string
    {
        return $this->id;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The invoice. */
    public function getInvoiceId(): string
    {
        return $this->invoiceId;
    }

    /** The step (0: before the due date; 1…: after it). */
    public function getStep(): int
    {
        return $this->step;
    }

    /** The date the step became due. */
    public function getDueOn(): DateImmutable
    {
        // The DATE as stored: Doctrine hydrates it at midnight in PHP's zone, never shifted to another zone.
        return new DateImmutable($this->dueOn->format('Y-m-d'));
    }

    /** The state. */
    public function getStatus(): ReminderStatus
    {
        return ReminderStatus::from($this->status);
    }

    /** How many recipients it went to. */
    public function getRecipientCount(): int
    {
        return $this->recipientCount;
    }

    /** The mail sender's reference. */
    public function getMailRef(): ?string
    {
        return $this->mailRef;
    }

    /** When it was claimed. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** When the sender accepted it. */
    public function getSentAt(): ?DateTimeImmutable
    {
        return $this->sentAt;
    }
}
