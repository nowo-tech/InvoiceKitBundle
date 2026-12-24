<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentOrigin;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * A payment or a refund was recorded (block D; after the commit, never on an idempotent replay): the payment id, the
 * signed amount, the method, the origin and the invoice's new payment status. No reference, no card data.
 */
final class InvoicePaymentRecorded extends InvoiceEvent
{
    /**
     * Wires the event.
     */
    public function __construct(TenantRef $tenant, ?ActorRef $actor, DateTimeImmutable $at, string $invoiceId, public readonly string $paymentId, public readonly Money $amount, public readonly PaymentMethod $method, public readonly PaymentOrigin $origin, public readonly PaymentStatus $status)
    {
        parent::__construct($tenant, $actor, $at, $invoiceId);
    }
}
