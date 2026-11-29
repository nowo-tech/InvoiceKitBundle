<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Tax;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxRateCatalogueInterface;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\TaxRateOption;

/**
 * The bundled rate catalogue (FR-010): Spain's VAT 21 / 10 / 4 / 0 % with their recargo de equivalencia rates
 * 5.2 / 1.4 / 0.5 / 0 % (block B uses them); no catalogue elsewhere (any rate is accepted). A host with an EU rate table
 * replaces it through `tax.rate_catalogue`. Stateless.
 */
final class BundledTaxRateCatalogue implements InvoiceTaxRateCatalogueInterface
{
    /**
     * {@inheritDoc}
     */
    public function rates(string $country, DateImmutable $on): array
    {
        if ($country !== 'ES') {
            return [];
        }

        return [
            new TaxRateOption(210_000, 'rate.general', 52_000),
            new TaxRateOption(100_000, 'rate.reduced', 14_000),
            new TaxRateOption(40_000, 'rate.super_reduced', 5_000),
            new TaxRateOption(0, 'rate.zero', 0),
        ];
    }
}
