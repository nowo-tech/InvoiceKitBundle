<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\TaxRateOption;

/**
 * The VAT rates of a country on a date (FR-010). Default: the bundled Spanish rates 21 / 10 / 4 / 0 % (with their
 * recargo rates 5.2 / 1.4 / 0.5 / 0 % for block B) and an empty list elsewhere (any rate accepted).
 */
interface InvoiceTaxRateCatalogueInterface
{
    /**
     * The rates; empty = no catalogue for the country (any rate between 0 and 100 % is accepted).
     *
     * @return list<TaxRateOption>
     */
    public function rates(string $country, DateImmutable $on): array;
}
