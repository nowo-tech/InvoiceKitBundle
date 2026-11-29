<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\Text;

use function array_map;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * One send of an invoice (table `<prefix>invoice_delivery`, FR-012): when, to whom, by whom and the mail reference.
 * Inserted after the mail sender accepted the e-mail.
 */
class InvoiceDelivery
{
    /** The recipients as a JSON list in a text column, so every engine can search it with LIKE (PostgreSQL `json` cannot). */
    private string $recipients;

    /** The recipients lower-cased in the same JSON form: the GDPR match key on every engine (SQLite `LOWER()` is ASCII only). */
    private string $recipientsKey;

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
        array $recipients,
        private DateTimeImmutable $sentAt,
        private ?string $actorId = null,
        private ?string $mailRef = null,
        private ?DateTimeImmutable $redactedAt = null,
    ) {
        $this->recipients    = self::encode($recipients);
        $this->recipientsKey = self::encode(self::keys($recipients));
    }

    /**
     * The recipients lower-cased.
     *
     * @param list<string> $recipients
     *
     * @return list<string>
     */
    public static function keys(array $recipients): array
    {
        return array_map(Text::emailKey(...), $recipients);
    }

    /**
     * The JSON text a recipient list is stored as; a recipient's own encoding is a substring of it.
     *
     * @param list<string> $recipients
     */
    public static function encode(array $recipients): string
    {
        return json_encode($recipients, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
        foreach ($this->getRecipients() as $recipient) {
            if (in_array(Text::emailKey($recipient), $emails, true)) {
                $kept[]  = $label;
                $changed = true;
            } else {
                $kept[] = $recipient;
            }
        }
        if ($changed) {
            $this->recipients    = self::encode($kept);
            $this->recipientsKey = self::encode(self::keys($kept));
            $this->redactedAt    = $now;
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

    /** The lower-cased recipients (JSON), the GDPR match key. */
    public function getRecipientsKey(): string
    {
        return $this->recipientsKey;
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
        $decoded = json_decode($this->recipients, true);
        $out     = [];
        foreach (is_array($decoded) ? $decoded : [] as $recipient) {
            if (is_string($recipient)) {
                $out[] = $recipient;
            }
        }

        return $out;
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
