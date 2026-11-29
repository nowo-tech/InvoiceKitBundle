<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxGroupTotal;

/**
 * One frozen tax group of an issued invoice (table `<prefix>invoice_tax_group`; the VeriFactu breakdown): inserted in the
 * issue unit, never changed.
 */
class InvoiceTaxGroup
{
    private string $taxCategory;

    private ?string $exemptionCode;

    private int $taxRateE4;

    private int $surchargeRateE4;

    private string $qualification;

    private int|string $baseMinor;

    private int|string $taxMinor;

    private int|string $surchargeMinor;

    private int|string|null $baseEurMinor;

    private int|string|null $taxEurMinor;

    private int|string|null $surchargeEurMinor;

    /**
     * The group of a calculator result.
     */
    public function __construct(private string $invoiceId, private string $tenantId, private string $groupKey, TaxGroupTotal $group)
    {
        $this->taxCategory       = $group->category->value;
        $this->exemptionCode     = $group->exemptionCode?->value;
        $this->taxRateE4         = $group->taxRateE4;
        $this->surchargeRateE4   = $group->surchargeRateE4;
        $this->qualification     = $group->qualification();
        $this->baseMinor         = $group->baseMinor;
        $this->taxMinor          = $group->taxMinor;
        $this->surchargeMinor    = $group->surchargeMinor;
        $this->baseEurMinor      = $group->baseEurMinor;
        $this->taxEurMinor       = $group->taxEurMinor;
        $this->surchargeEurMinor = $group->surchargeEurMinor;
    }

    /**
     * The group as a calculator result.
     */
    public function toTotal(): TaxGroupTotal
    {
        return new TaxGroupTotal(
            $this->groupKey,
            TaxCategory::from($this->taxCategory),
            $this->taxRateE4,
            $this->surchargeRateE4,
            $this->exemptionCode === null ? null : ExemptionCode::from($this->exemptionCode),
            (int) $this->baseMinor,
            (int) $this->taxMinor,
            (int) $this->surchargeMinor,
            $this->baseEurMinor === null ? null : (int) $this->baseEurMinor,
            $this->taxEurMinor === null ? null : (int) $this->taxEurMinor,
            $this->surchargeEurMinor === null ? null : (int) $this->surchargeEurMinor,
        );
    }

    /** The invoice. */
    public function getInvoiceId(): string
    {
        return $this->invoiceId;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The VeriFactu qualification (`S1`, `N2`, `E1`–`E6`). */
    public function getQualification(): string
    {
        return $this->qualification;
    }
}
