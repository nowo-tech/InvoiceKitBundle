<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Tax scenario of an invoice, from the issuer and customer countries: domestic, export, and intra-EU B2B (block B: a
 * business customer of another member state with a valid VIES answer, or a VIES failure confirmed at the issue: reverse
 * charge). Intra-EU B2C stays domestic (OSS is out of scope).
 */
enum TaxScenario: string
{
    case Domestic   = 'domestic';
    case IntraEuB2b = 'intra_eu_b2b';
    case IntraEuB2c = 'intra_eu_b2c';
    case Export     = 'export';
}
