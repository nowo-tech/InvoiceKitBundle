<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * The answer of a VIES check (block B, FR-023): the VAT number is valid, invalid, or the service could not answer.
 */
enum ViesStatus: string
{
    case Valid       = 'valid';
    case Invalid     = 'invalid';
    case Unavailable = 'unavailable';
}
