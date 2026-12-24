<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;

/**
 * One line of an invoice page (minor units, e4 quantities and rates).
 */
final readonly class InvoiceLineView
{
    /**
     * Wires the line.
     */
    public function __construct(
        public string $id,
        public int $position,
        public string $description,
        public int $quantityE4,
        public int $unitPriceMinor,
        public ?int $discountPercentE4,
        public ?int $discountMinor,
        public int $baseMinor,
        public TaxCategory $taxCategory,
        public int $taxRateE4,
        public ?ExemptionCode $exemptionCode,
        public ?string $exemptionReason,
        public SupplyKind $supplyKind,
        public ?string $productRef,
        public ?string $sku,
        public ?string $sourceLineRef,
        public bool $subjectToWithholding = false,
    ) {
    }
}
