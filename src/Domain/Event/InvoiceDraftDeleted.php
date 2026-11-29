<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * A draft was deleted (hard delete; drafts have no number, so no gap).
 */
final class InvoiceDraftDeleted extends InvoiceEvent
{
    /**
     * Wires the event.
     */
    public function __construct(TenantRef $tenant, ?ActorRef $actor, DateTimeImmutable $at, string $invoiceId)
    {
        parent::__construct($tenant, $actor, $at, $invoiceId);
    }
}
