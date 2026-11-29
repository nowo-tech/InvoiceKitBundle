<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * A draft was created (blank or from a source).
 */
final class InvoiceDraftCreated extends InvoiceEvent
{
    /**
     * Wires the event.
     */
    public function __construct(TenantRef $tenant, ?ActorRef $actor, DateTimeImmutable $at, string $invoiceId, public readonly ?SourceRef $source = null)
    {
        parent::__construct($tenant, $actor, $at, $invoiceId);
    }
}
