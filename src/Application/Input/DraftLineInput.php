<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Input;

use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;

/**
 * One draft line as typed (validated by the draft service, problems keyed `lines.<n>.<field>`): description,
 * quantity (e4), unit price (minor units), discount (percent e4 or amount), tax category and rate (e4), exemption
 * code and reason (exempt lines), supply kind, references and whether the line is subject to the IRPF withholding
 * (block B; applied only when the withholding is offered: a Spanish issuer and a Spanish business customer).
 */
final readonly class DraftLineInput
{
    /**
     * Wires the line.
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
        public ?string $exemptionReason = null,
        public ?string $productRef = null,
        public ?string $sku = null,
        public ?string $sourceLineRef = null,
        public bool $subjectToWithholding = false,
    ) {
    }
}
