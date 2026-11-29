<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Goods or services (Q-IK-14): the export and reverse-charge mentions and codes differ.
 */
enum SupplyKind: string
{
    case Goods    = 'goods';
    case Services = 'services';
}
