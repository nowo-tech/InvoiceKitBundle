<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The PDF of an issued invoice was stored (its SHA-256).
 */
final class InvoiceDocumentStored extends InvoiceEvent
{
    /**
     * Wires the event.
     */
    public function __construct(TenantRef $tenant, ?ActorRef $actor, DateTimeImmutable $at, string $invoiceId, public readonly string $hash)
    {
        parent::__construct($tenant, $actor, $at, $invoiceId);
    }
}
