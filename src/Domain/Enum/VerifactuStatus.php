<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * VeriFactu record status (block C); block A keeps off.
 */
enum VerifactuStatus: string
{
    case Off       = 'off';
    case Chained   = 'chained';
    case Submitted = 'submitted';
    case Rejected  = 'rejected';
    case Failed    = 'failed';
}
