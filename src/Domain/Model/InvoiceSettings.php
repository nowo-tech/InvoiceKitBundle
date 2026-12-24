<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;

/**
 * Per-tenant invoicing settings (table `<prefix>invoice_settings`): retention years (≥ 4, default 6) and the e-mail
 * template (subject and body with the tokens `{number}`, `{customer}`, `{total}`, `{due_date}`, `{issuer}`); block D2:
 * the payment reminders ({@see ReminderSettings}, off by default).
 */
class InvoiceSettings
{
    private int $version = 1;

    private bool $remindersEnabled = false;

    private int $reminderDaysBefore = 0;

    private int $reminderEveryDays = 7;

    private int $reminderMax = 3;

    private ?string $reminderSubject = null;

    private ?string $reminderBody = null;

    /**
     * Wires the row.
     */
    public function __construct(
        private string $tenantId,
        private int $retentionYears,
        private ?string $mailSubject,
        private ?string $mailBody,
        private DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * Changes the settings.
     */
    public function change(int $retentionYears, ?string $mailSubject, ?string $mailBody, DateTimeImmutable $now): void
    {
        $this->retentionYears = $retentionYears;
        $this->mailSubject    = $mailSubject;
        $this->mailBody       = $mailBody;
        $this->updatedAt      = $now;
        ++$this->version;
    }

    /**
     * Changes the payment reminders (block D2).
     */
    public function changeReminders(ReminderSettings $reminders, DateTimeImmutable $now): void
    {
        $this->remindersEnabled   = $reminders->enabled;
        $this->reminderDaysBefore = $reminders->daysBefore;
        $this->reminderEveryDays  = $reminders->everyDays;
        $this->reminderMax        = $reminders->maxCount;
        $this->reminderSubject    = $reminders->subject;
        $this->reminderBody       = $reminders->body;
        $this->updatedAt          = $now;
    }

    /** The payment reminders (block D2). */
    public function getReminders(): ReminderSettings
    {
        return new ReminderSettings($this->remindersEnabled, $this->reminderDaysBefore, $this->reminderEveryDays, $this->reminderMax, $this->reminderSubject, $this->reminderBody);
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** Years kept after the end of the year of issue. */
    public function getRetentionYears(): int
    {
        return $this->retentionYears;
    }

    /** The e-mail subject template. */
    public function getMailSubject(): ?string
    {
        return $this->mailSubject;
    }

    /** The e-mail body template. */
    public function getMailBody(): ?string
    {
        return $this->mailBody;
    }

    /** The version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /** The last change. */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
