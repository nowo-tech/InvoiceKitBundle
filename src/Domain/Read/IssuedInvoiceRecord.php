<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxGroupTotal;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * An invoice as it is frozen inside the issue unit (contract §9 step 6), the input of the issue participant: tenant,
 * id, type, number, dates, the issuer snapshot fields (no IBAN), the customer snapshot, the tax groups with EUR
 * counter-values, the totals in minor units of the currency and in EUR.
 *
 * Amounts: `$netMinor` is Σ bases, `$taxMinor` Σ VAT, `$surchargeMinor` Σ recargo de equivalencia, `$withholdingMinor`
 * the IRPF withholding (positive, deducted). **`$totalMinor` is the amount payable, after the withholding**
 * (net + tax + surcharge − withholding); {@see self::grossMinor()} is net + tax + surcharge, the VeriFactu
 * `ImporteTotal` (the withholding is not deducted there). `$totalEurMinor` is the EUR counter-value of `$totalMinor`
 * and `$grossEurMinor` that of the gross (EUR net + VAT + recargo; null for a euro invoice or without a rate), so
 * {@see self::withholdingEurMinor()} is the withholding in EUR.
 *
 * A rectifying invoice (block B; block C request 2) also carries the VeriFactu `TipoRectificativa`
 * (`$rectificationKind`: `I` by differences, `S` by substitution; v1 issues `I` only, see
 * {@see RectificationKind::verifactuType()}), the cause (`R1` – `R4`, the record's
 * `TipoFactura`) and the rectified invoices (number and issue date; one in v1). Every other type has them null / empty.
 * Pro-formas never reach the participant.
 */
final readonly class IssuedInvoiceRecord
{
    /**
     * @param array<string, string|null> $issuer issuer snapshot fields
     * @param list<TaxGroupTotal> $groups
     * @param 'I'|'S'|null $rectificationKind
     * @param list<RectifiedInvoiceRef> $rectifiedInvoices
     */
    public function __construct(
        public TenantRef $tenant,
        public string $invoiceId,
        public DocumentType $type,
        public string $number,
        public string $seriesKey,
        public DateImmutable $issueDate,
        public ?DateImmutable $operationDate,
        public array $issuer,
        public CustomerSnapshot $customer,
        public TaxScenario $scenario,
        public array $groups,
        public string $currency,
        public int $netMinor,
        public int $taxMinor,
        public int $totalMinor,
        public ?int $totalEurMinor,
        public ?string $rectificationKind = null,
        public ?RectificationCause $rectificationCause = null,
        public array $rectifiedInvoices = [],
        public int $surchargeMinor = 0,
        public int $withholdingMinor = 0,
        public ?int $withholdingRateE4 = null,
        public ?int $grossEurMinor = null,
    ) {
    }

    /**
     * Σ bases + Σ VAT + Σ recargo, the withholding not deducted: the VeriFactu `ImporteTotal`.
     */
    public function grossMinor(): int
    {
        return $this->totalMinor + $this->withholdingMinor;
    }

    /**
     * The withholding in EUR (gross − total in EUR; null without EUR counter-values).
     */
    public function withholdingEurMinor(): ?int
    {
        return $this->grossEurMinor === null || $this->totalEurMinor === null ? null : $this->grossEurMinor - $this->totalEurMinor;
    }
}
