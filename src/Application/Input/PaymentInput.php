<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Input;

use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\Money;

/**
 * A payment (`$amount` > 0) or a refund (< 0) of an invoice (block D, FR-040): the amount in the invoice's currency
 * (another currency is refused, never converted), the date in the tenant's zone (not after today), the method, an
 * optional reference (one line of at most 140 characters; a card number is refused) and the idempotency key of the
 * request (1 – 128 visible ASCII characters, unique per tenant: a replay of the same request answers the first payment).
 */
final readonly class PaymentInput
{
    /**
     * Wires the payment.
     */
    public function __construct(
        public Money $amount,
        public DateImmutable $paidOn,
        public PaymentMethod $method,
        public string $idempotencyKey,
        public ?string $reference = null,
    ) {
    }
}
