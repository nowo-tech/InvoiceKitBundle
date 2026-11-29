<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * Base of the kit's events (contract §19): dispatched after the commit, ids and value objects only (REQ-ARCH-001); a
 * rolled-back or replayed unit dispatches nothing.
 */
abstract class InvoiceEvent
{
    /**
     * Wires the common fields.
     */
    public function __construct(public readonly TenantRef $tenant, public readonly ?ActorRef $actor, public readonly DateTimeImmutable $at, public readonly string $invoiceId)
    {
    }
}
