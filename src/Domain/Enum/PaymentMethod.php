<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * How a payment or a refund was made (block D, FR-040). `gateway` is the host's online collection (block D3).
 */
enum PaymentMethod: string
{
    case Transfer    = 'transfer';
    case Card        = 'card';
    case Cash        = 'cash';
    case DirectDebit = 'direct_debit';
    case Gateway     = 'gateway';
    case Other       = 'other';
}
