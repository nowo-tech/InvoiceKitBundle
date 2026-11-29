<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Tax category of a line: standard VAT, exempt (needs an exemption code and reason), not subject, reverse charge (block B).
 */
enum TaxCategory: string
{
    case Standard      = 'standard';
    case Exempt        = 'exempt';
    case NotSubject    = 'not_subject';
    case ReverseCharge = 'reverse_charge';
}
