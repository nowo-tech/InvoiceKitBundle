<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Event;

/**
 * An invoice became fully paid (block D: its payment status moved to `paid` by a payment, never on a replay).
 */
final class InvoicePaid extends InvoiceEvent
{
}
