<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * A payment reminder was handed to the mail sender (block D2): the step and the number of recipients only.
 */
final class InvoiceReminderSent extends InvoiceEvent
{
    /**
     * Wires the event.
     */
    public function __construct(TenantRef $tenant, ?ActorRef $actor, DateTimeImmutable $at, string $invoiceId, public readonly int $step, public readonly int $recipientCount)
    {
        parent::__construct($tenant, $actor, $at, $invoiceId);
    }
}
