<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Exemption causes of an exempt line (E1 art. 20, E2 art. 21, E3 art. 22, E4 arts. 23-24, E5 art. 25, E6 other).
 */
enum ExemptionCode: string
{
    case E1 = 'E1';
    case E2 = 'E2';
    case E3 = 'E3';
    case E4 = 'E4';
    case E5 = 'E5';
    case E6 = 'E6';
}
