<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Tax;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;

/**
 * One line as the calculator sees it: quantity (e4), unit price (minor units), discount (percent e4 or amount, never
 * both), tax category, VAT and recargo rates (e4), exemption code, supply kind and whether the line is subject to the
 * withholding.
 */
final readonly class LineInput
{
    /**
     * @throws InvalidArgumentException both discounts, or a rate out of 0 – 100 %
     */
    public function __construct(
        public int $quantityE4,
        public int $unitPriceMinor,
        public int $taxRateE4,
        public TaxCategory $category = TaxCategory::Standard,
        public ?int $discountPercentE4 = null,
        public ?int $discountMinor = null,
        public int $surchargeRateE4 = 0,
        public ?ExemptionCode $exemptionCode = null,
        public bool $subjectToWithholding = false,
        public SupplyKind $supplyKind = SupplyKind::Services,
    ) {
        if ($discountPercentE4 !== null && $discountMinor !== null) {
            throw new InvalidArgumentException('A discount is a percentage or an amount, not both.');
        }
        new Percent($taxRateE4);
        new Percent($surchargeRateE4);
        if ($discountPercentE4 !== null) {
            new Percent($discountPercentE4);
        }
    }

    /**
     * The same line with another category, rates and exemption (the scenario's rules).
     */
    public function withTax(TaxCategory $category, int $taxRateE4, int $surchargeRateE4, ?ExemptionCode $code): self
    {
        return new self($this->quantityE4, $this->unitPriceMinor, $taxRateE4, $category, $this->discountPercentE4, $this->discountMinor, $surchargeRateE4, $code, $this->subjectToWithholding, $this->supplyKind);
    }

    /**
     * The key of the line's tax group: category, VAT rate, recargo rate and exemption code.
     */
    public function groupKey(): string
    {
        return $this->category->value . ':' . $this->taxRateE4 . ':' . $this->surchargeRateE4 . ':' . ($this->exemptionCode->value ?? '');
    }
}
