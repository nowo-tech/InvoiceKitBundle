<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentOrigin;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\Money;

/**
 * One payment or refund of an invoice (block D): the date in the tenant's zone, the signed amount (a refund is
 * negative) and its EUR counter-value (null for a euro invoice or without a rate), the method, the reference
 * (untrusted text, printed escaped), who recorded it and how, and its void. The idempotency key is never shown.
 */
final readonly class PaymentView
{
    /**
     * Wires the row.
     */
    public function __construct(
        public string $id,
        public string $invoiceId,
        public DateImmutable $paidOn,
        public Money $amount,
        public ?Money $amountEur,
        public PaymentMethod $method,
        public ?string $reference,
        public string $actorId,
        public PaymentOrigin $origin,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $voidedAt = null,
        public ?string $voidedBy = null,
    ) {
    }

    /** Whether it still counts (not voided). */
    public function isLive(): bool
    {
        return !$this->voidedAt instanceof DateTimeImmutable;
    }

    /** Whether it is a refund (a negative amount). */
    public function isRefund(): bool
    {
        return $this->amount->minor < 0;
    }
}
