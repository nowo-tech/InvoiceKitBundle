<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxGroupTotal;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\ViesResult;

/**
 * One invoice page (contract §6, ≤ 12 queries): the row, the lines, the tax groups (frozen on an issued invoice,
 * computed on a draft), the customer snapshot and references, the issuer snapshot (the IBAN masked), the rate and EUR
 * figures, the texts and mentions, the deliveries.
 *
 * Block B: what a rectifying invoice rectifies (`$rectifies`) and the rectifying invoices of an original
 * (`$rectifiedBy`), the pro-forma links both ways, the stored VIES answer (a warning on the page unless valid) and
 * whether the reverse charge was confirmed on a failed one, whether the recargo de equivalencia applies, and whether the
 * withholding is offered (a Spanish issuer and a Spanish business customer); `$recargoChoice` is the draft's own recargo
 * choice (null: from the customer's flag); `$withholdingChoiceE4` the draft's own withholding choice (null: the
 * issuer's default), `$withholdingRateE4` the rate the pricing applied (null: none). The lines of an issued document
 * show the category, rate and exemption the issue froze; a draft's lines are shown as typed.
 */
final readonly class InvoiceDetail
{
    /**
     * @param list<InvoiceLineView> $lines
     * @param list<TaxGroupTotal> $groups
     * @param array<string, string|null>|null $issuer issuer snapshot (field => value; `iban` masked)
     * @param list<string> $mentions
     * @param list<DeliveryView> $deliveries
     * @param list<RectifyingInvoiceView> $rectifiedBy
     */
    public function __construct(
        public InvoiceView $invoice,
        public array $lines,
        public array $groups,
        public ?CustomerSnapshot $customer,
        public ?CustomerRef $customerRef,
        public ?SourceRef $source,
        public ?array $issuer,
        public TaxScenario $scenario,
        public ?DateImmutable $operationDate,
        public ?ExchangeRate $rate,
        public int $surchargeMinor,
        public ?int $withholdingRateE4,
        public int $withholdingMinor,
        public ?int $taxEurMinor,
        public ?int $totalEurMinor,
        public ?string $paymentTerms,
        public ?string $customerNotes,
        public ?string $internalNotes,
        public array $mentions,
        public array $deliveries,
        public ?string $documentHash,
        public VerifactuStatus $verifactu,
        public string $locale,
        public string $createdBy,
        public ?string $issuedBy,
        public ?RectificationView $rectifies = null,
        public array $rectifiedBy = [],
        public ?string $proformaId = null,
        public ?string $convertedInvoiceId = null,
        public ?ViesResult $vies = null,
        public bool $viesOverridden = false,
        public bool $recargo = false,
        public bool $withholdingOffered = false,
        public ?bool $recargoChoice = null,
        public ?int $withholdingChoiceE4 = null,
    ) {
    }
}
