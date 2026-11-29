<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * An invoice was issued: its number, type, source and customer references.
 */
final class InvoiceIssued extends InvoiceEvent
{
    /**
     * Wires the event.
     */
    public function __construct(TenantRef $tenant, ?ActorRef $actor, DateTimeImmutable $at, string $invoiceId, public readonly string $number, public readonly DocumentType $type, public readonly ?SourceRef $source, public readonly ?CustomerRef $customer)
    {
        parent::__construct($tenant, $actor, $at, $invoiceId);
    }
}
