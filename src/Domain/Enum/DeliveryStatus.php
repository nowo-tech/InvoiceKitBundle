<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Delivery dimension of an invoice: not sent, or sent (each send is recorded; a re-send keeps sent).
 */
enum DeliveryStatus: string
{
    case NotSent = 'not_sent';
    case Sent    = 'sent';
}
