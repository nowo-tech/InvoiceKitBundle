<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;

/**
 * One line of a source document as the host gives it (copied onto the draft, then editable): description, quantity
 * (e4), unit price (minor units), discount (percent e4 or amount, not both), tax category and rate, supply kind and
 * references.
 */
final readonly class SourceLine
{
    /**
     * @throws InvalidArgumentException a field out of its rule
     */
    public function __construct(
        public string $description,
        public int $quantityE4,
        public int $unitPriceMinor,
        public int $taxRateE4,
        public TaxCategory $taxCategory = TaxCategory::Standard,
        public SupplyKind $supplyKind = SupplyKind::Services,
        public ?int $discountPercentE4 = null,
        public ?int $discountMinor = null,
        public ?ExemptionCode $exemptionCode = null,
        public ?string $productRef = null,
        public ?string $sku = null,
        public ?string $sourceLineRef = null,
    ) {
        Text::line($description, 2000, 'A line description');
        new Quantity($quantityE4);
        new Percent($taxRateE4);
        if ($discountPercentE4 !== null && $discountMinor !== null) {
            throw new InvalidArgumentException('A discount is a percentage or an amount, not both.');
        }
        if ($discountPercentE4 !== null) {
            new Percent($discountPercentE4);
        }
        Text::optionalLine($productRef, 128, 'A product reference');
        Text::optionalLine($sku, 64, 'A SKU');
        Text::optionalLine($sourceLineRef, 128, 'A source line reference');
    }
}
