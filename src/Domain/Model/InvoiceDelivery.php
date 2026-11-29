<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;

use function in_array;
use function strtolower;

/**
 * One send of an invoice (table `<prefix>invoice_delivery`, FR-012): when, to whom, by whom and the mail reference.
 * Inserted after the mail sender accepted the e-mail.
 */
class InvoiceDelivery
{
    /**
     * Wires the row.
     *
     * @param list<string> $recipients
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $invoiceId,
        private string $kind,
        private array $recipients,
        private DateTimeImmutable $sentAt,
        private ?string $actorId = null,
        private ?string $mailRef = null,
        private ?DateTimeImmutable $redactedAt = null,
    ) {
    }

    /**
     * Replaces the recipients matching one of `$emails` (exact, lower-cased) with `$label` (GDPR erasure of a contact,
     * the retention redaction); whether anything changed.
     *
     * @param list<string> $emails
     */
    public function redactRecipients(array $emails, string $label, DateTimeImmutable $now): bool
    {
        $changed = false;
        $kept    = [];
        foreach ($this->recipients as $recipient) {
            if (in_array(strtolower($recipient), $emails, true)) {
                $kept[]  = $label;
                $changed = true;
            } else {
                $kept[] = $recipient;
            }
        }
        if ($changed) {
            $this->recipients = $kept;
            $this->redactedAt = $now;
        }

        return $changed;
    }

    /**
     * Replaces the actor id (GDPR erasure of a person of the host).
     */
    public function replaceActor(string $pseudonym): void
    {
        $this->actorId = $pseudonym;
    }

    /** When recipients were redacted. */
    public function getRedactedAt(): ?DateTimeImmutable
    {
        return $this->redactedAt;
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

    /** `send` (block D adds `reminder`). */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * The recipients.
     *
     * @return list<string>
     */
    public function getRecipients(): array
    {
        return $this->recipients;
    }

    /** When it was handed over. */
    public function getSentAt(): DateTimeImmutable
    {
        return $this->sentAt;
    }

    /** Who sent it. */
    public function getActorId(): ?string
    {
        return $this->actorId;
    }

    /** The mail sender's reference. */
    public function getMailRef(): ?string
    {
        return $this->mailRef;
    }
}
