<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\TaxIdCheck;

/**
 * Tax id validation (FR-003; the same validator serves issuer and customer). Default: the kit's pure validator (Spanish
 * NIF / NIE / CIF checksum, EU VAT formats per country, free text elsewhere).
 */
interface InvoiceTaxIdValidatorInterface
{
    /**
     * Validates a typed tax id for a country (ISO 3166-1 alpha-2).
     */
    public function validate(string $value, string $country): TaxIdCheck;
}
