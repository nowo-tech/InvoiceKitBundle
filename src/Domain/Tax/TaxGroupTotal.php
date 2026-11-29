<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Tax;

use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;

/**
 * One tax group of an invoice (the VeriFactu breakdown): its key, category, rates, exemption code, the sum of the line
 * bases and the tax and recargo rounded once on that sum; EUR counter-values for a non-euro invoice.
 */
final readonly class TaxGroupTotal
{
    /**
     * Wires the group.
     */
    public function __construct(
        public string $key,
        public TaxCategory $category,
        public int $taxRateE4,
        public int $surchargeRateE4,
        public ?ExemptionCode $exemptionCode,
        public int $baseMinor,
        public int $taxMinor,
        public int $surchargeMinor,
        public ?int $baseEurMinor = null,
        public ?int $taxEurMinor = null,
        public ?int $surchargeEurMinor = null,
    ) {
    }

    /**
     * The VeriFactu qualification of the group: `S1` subject, `N2` not subject by location, `E1`–`E6` exempt.
     */
    public function qualification(): string
    {
        return match ($this->category) {
            TaxCategory::Exempt     => $this->exemptionCode->value ?? 'E6',
            TaxCategory::NotSubject => 'N2',
            default                 => 'S1',
        };
    }

    /**
     * The group with its EUR counter-values.
     */
    public function withEur(int $base, int $tax, int $surcharge): self
    {
        return new self($this->key, $this->category, $this->taxRateE4, $this->surchargeRateE4, $this->exemptionCode, $this->baseMinor, $this->taxMinor, $this->surchargeMinor, $base, $tax, $surcharge);
    }
}
