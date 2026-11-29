<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;

/**
 * One VAT rate of a country's catalogue: the rate (e4), its recargo de equivalencia rate (e4, block B) and a label key.
 */
final readonly class TaxRateOption
{
    /**
     * Wires the option.
     */
    public function __construct(public int $rateE4, public string $label, public int $surchargeRateE4 = 0, public TaxCategory $category = TaxCategory::Standard)
    {
        new Percent($rateE4);
        new Percent($surchargeRateE4);
    }
}
