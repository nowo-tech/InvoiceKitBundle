<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * A rectifying invoice was issued (block B): its id (`invoiceId`) and number, the original's id and number, the kind,
 * the cause and the original's new lifecycle (`rectified_partially` or `voided`). No amount.
 */
final class InvoiceRectified extends InvoiceEvent
{
    /**
     * Wires the event.
     */
    public function __construct(TenantRef $tenant, ?ActorRef $actor, DateTimeImmutable $at, string $invoiceId, public readonly string $number, public readonly string $originalId, public readonly string $originalNumber, public readonly RectificationKind $kind, public readonly RectificationCause $cause, public readonly Lifecycle $originalLifecycle)
    {
        parent::__construct($tenant, $actor, $at, $invoiceId);
    }
}
