<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Business or consumer customer.
 */
enum CustomerKind: string
{
    case Business = 'business';
    case Consumer = 'consumer';
}
