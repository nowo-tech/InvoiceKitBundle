<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;

/**
 * Per-tenant invoicing settings (table `<prefix>invoice_settings`): retention years (≥ 4, default 6) and the e-mail
 * template (subject and body with the tokens `{number}`, `{customer}`, `{total}`, `{due_date}`, `{issuer}`).
 */
class InvoiceSettings
{
    private int $version = 1;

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
