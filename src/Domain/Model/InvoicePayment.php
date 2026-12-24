<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentOrigin;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;

/**
 * One payment or refund of an invoice (table `<prefix>invoice_payment`, block D, FR-040): the date in the tenant's
 * zone, the signed amount in minor units of the invoice's currency (a refund is negative) and its EUR counter-value at
 * the invoice's frozen rate (non-euro invoices with a rate), the method, an optional reference (one line, never card
 * data), who recorded it and how (`manual` / `gateway`), and its idempotency key (unique per tenant) with the hash of
 * the request it answered. Rows are never deleted or edited: a mistake is voided ({@see self::void()}), which the
 * persistence guard allows once and nothing else.
 */
class InvoicePayment
{
    private ?DateTimeImmutable $voidedAt = null;

    private ?string $voidedBy = null;

    private DateTimeImmutable $paidOn;

    private string $method;

    private string $origin;

    /**
     * Wires the row.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $invoiceId,
        DateImmutable $paidOn,
        private int $amountMinor,
        private string $currency,
        private ?int $amountEurMinor,
        PaymentMethod $method,
        private ?string $reference,
        private string $actorId,
        PaymentOrigin $origin,
        private string $idempotencyKey,
        private string $requestHash,
        private DateTimeImmutable $createdAt,
    ) {
        $this->paidOn = $paidOn->toDateTime();
        $this->method = $method->value;
        $this->origin = $origin->value;
    }

    /**
     * Voids the row (a mistake; the invoice's paid amount is moved back by the caller in the same unit).
     *
     * @throws InvoiceLockedException already voided
     */
    public function void(string $actorId, DateTimeImmutable $now): void
    {
        if ($this->voidedAt instanceof DateTimeImmutable) {
            throw new InvoiceLockedException();
        }
        $this->voidedAt = $now;
        $this->voidedBy = $actorId;
    }

    /**
     * Clears the free-text reference (the retention redaction, together with the invoice's customer snapshot: a
     * transfer's wording often names the payer). Erasure keeps it (an accounting record). Idempotent.
     */
    public function redactReference(): void
    {
        $this->reference = null;
    }

    /** Whether the row still counts (not voided). */
    public function isLive(): bool
    {
        return !$this->voidedAt instanceof DateTimeImmutable;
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

    /** The payment date in the tenant's zone. */
    public function getPaidOn(): DateImmutable
    {
        // The DATE as stored: Doctrine hydrates it at midnight in PHP's zone, never shifted to another zone.
        return new DateImmutable($this->paidOn->format('Y-m-d'));
    }

    /** The signed amount in minor units (a refund is negative). */
    public function getAmountMinor(): int
    {
        return $this->amountMinor;
    }

    /** The currency (the invoice's). */
    public function getCurrency(): string
    {
        return $this->currency;
    }

    /** The EUR counter-value at the invoice's frozen rate (null: a euro invoice, or no rate). */
    public function getAmountEurMinor(): ?int
    {
        return $this->amountEurMinor;
    }

    /** The method. */
    public function getMethod(): PaymentMethod
    {
        return PaymentMethod::from($this->method);
    }

    /** The reference (one line; never card data). */
    public function getReference(): ?string
    {
        return $this->reference;
    }

    /** Who recorded it. */
    public function getActorId(): string
    {
        return $this->actorId;
    }

    /** How it was recorded. */
    public function getOrigin(): PaymentOrigin
    {
        return PaymentOrigin::from($this->origin);
    }

    /** The idempotency key (unique per tenant). */
    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    /** The SHA-256 of the request the row answered (a replay with another request is refused). */
    public function getRequestHash(): string
    {
        return $this->requestHash;
    }

    /** When it was recorded. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** When it was voided. */
    public function getVoidedAt(): ?DateTimeImmutable
    {
        return $this->voidedAt;
    }

    /** Who voided it. */
    public function getVoidedBy(): ?string
    {
        return $this->voidedBy;
    }
}
