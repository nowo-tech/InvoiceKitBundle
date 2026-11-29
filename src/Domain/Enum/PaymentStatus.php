<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Payment dimension of an invoice (payments are block D; block A keeps unpaid with the outstanding amount).
 */
enum PaymentStatus: string
{
    case Unpaid        = 'unpaid';
    case PartiallyPaid = 'partially_paid';
    case Paid          = 'paid';
    case Refundable    = 'refundable';
}
