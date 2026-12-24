<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * A payment or a refund was voided (block D): the payment id and the invoice's new payment status.
 */
final class InvoicePaymentVoided extends InvoiceEvent
{
    /**
     * Wires the event.
     */
    public function __construct(TenantRef $tenant, ?ActorRef $actor, DateTimeImmutable $at, string $invoiceId, public readonly string $paymentId, public readonly PaymentStatus $status)
    {
        parent::__construct($tenant, $actor, $at, $invoiceId);
    }
}
