<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Tax scenario of an invoice, from the issuer and customer countries (block A: domestic and export; intra-EU B2B with
 * a valid VIES result is block B, until then such a customer is invoiced domestically).
 */
enum TaxScenario: string
{
    case Domestic   = 'domestic';
    case IntraEuB2b = 'intra_eu_b2b';
    case IntraEuB2c = 'intra_eu_b2c';
    case Export     = 'export';
}
