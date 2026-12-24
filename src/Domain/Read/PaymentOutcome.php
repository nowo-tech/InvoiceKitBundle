<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Value\Money;

/**
 * The outcome of a payment write (block D): the payment, and the invoice's payment status, paid and outstanding
 * amounts and version right after it. `$replayed`: the idempotency key was already used for this same request, so
 * nothing was written and `$payment` is the first call's payment (the figures are the invoice's as read under its lock
 * now).
 */
final readonly class PaymentOutcome
{
    /**
     * Wires the outcome.
     */
    public function __construct(
        public PaymentView $payment,
        public PaymentStatus $status,
        public Money $paid,
        public Money $outstanding,
        public int $version,
        public bool $replayed = false,
    ) {
    }
}
