<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;

/**
 * One line of an invoice (table `<prefix>invoice_line`): written as a set while the invoice is a draft, frozen with it
 * at issue (the persistence guard refuses any change to the lines of an issued invoice). Immutable object: a draft edit
 * replaces the lines.
 */
class InvoiceLine
{
    /**
     * Wires the line (the base is the calculator's).
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $invoiceId,
        private int $position,
        private string $description,
        private int|string $quantityE4,
        private int|string $unitPriceMinor,
        private int|string $baseMinor,
        private TaxCategory $taxCategory,
        private int $taxRateE4,
        private SupplyKind $supplyKind = SupplyKind::Services,
        private ?int $discountPercentE4 = null,
        private int|string|null $discountMinor = null,
        private ?ExemptionCode $exemptionCode = null,
        private ?string $exemptionReason = null,
        private int $surchargeRateE4 = 0,
        private bool $subjectToWithholding = false,
        private ?string $productRef = null,
        private ?string $sku = null,
        private ?string $sourceLineRef = null,
    ) {
    }

    /**
     * The line as the calculator sees it.
     */
    public function toInput(): LineInput
    {
        return new LineInput($this->getQuantityE4(), $this->getUnitPriceMinor(), $this->taxRateE4, $this->taxCategory, $this->discountPercentE4, $this->getDiscountMinor(), $this->surchargeRateE4, $this->exemptionCode, $this->subjectToWithholding, $this->supplyKind);
    }

    /**
     * Freezes the tax the issue applied (block B, contract §9b): a draft's lines are stored as typed, an issued
     * invoice's as its scenario's rules and the recargo applied them, so a later version of the rules never changes how
     * an issued invoice reads. Only inside the issue unit (the persistence guard refuses a change of the lines once the
     * invoice is issued).
     */
    public function freezeTax(LineInput $applied): void
    {
        $this->taxCategory     = $applied->category;
        $this->taxRateE4       = $applied->taxRateE4;
        $this->surchargeRateE4 = $applied->surchargeRateE4;
        $this->exemptionCode   = $applied->exemptionCode;
    }

    /** The id. */
    public function getId(): string
    {
        return $this->id;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The invoice. */
    public function getInvoiceId(): string
    {
        return $this->invoiceId;
    }

    /** The position (0-based). */
    public function getPosition(): int
    {
        return $this->position;
    }

    /** The description. */
    public function getDescription(): string
    {
        return $this->description;
    }

    /** The quantity (e4). */
    public function getQuantityE4(): int
    {
        return (int) $this->quantityE4;
    }

    /** The unit price (minor units). */
    public function getUnitPriceMinor(): int
    {
        return (int) $this->unitPriceMinor;
    }

    /** The rounded base (minor units). */
    public function getBaseMinor(): int
    {
        return (int) $this->baseMinor;
    }

    /** The tax category. */
    public function getTaxCategory(): TaxCategory
    {
        return $this->taxCategory;
    }

    /** The VAT rate (e4). */
    public function getTaxRateE4(): int
    {
        return $this->taxRateE4;
    }

    /** Goods or services. */
    public function getSupplyKind(): SupplyKind
    {
        return $this->supplyKind;
    }

    /** The percent discount (e4). */
    public function getDiscountPercentE4(): ?int
    {
        return $this->discountPercentE4;
    }

    /** The amount discount (minor units). */
    public function getDiscountMinor(): ?int
    {
        return $this->discountMinor === null ? null : (int) $this->discountMinor;
    }

    /** The exemption code of an exempt line. */
    public function getExemptionCode(): ?ExemptionCode
    {
        return $this->exemptionCode;
    }

    /** The exemption reason of an exempt line. */
    public function getExemptionReason(): ?string
    {
        return $this->exemptionReason;
    }

    /** The recargo rate (e4; block B). */
    public function getSurchargeRateE4(): int
    {
        return $this->surchargeRateE4;
    }

    /** Whether the line is subject to the withholding (block B). */
    public function isSubjectToWithholding(): bool
    {
        return $this->subjectToWithholding;
    }

    /** The host's product reference. */
    public function getProductRef(): ?string
    {
        return $this->productRef;
    }

    /** The SKU. */
    public function getSku(): ?string
    {
        return $this->sku;
    }

    /** The source line reference. */
    public function getSourceLineRef(): ?string
    {
        return $this->sourceLineRef;
    }
}
