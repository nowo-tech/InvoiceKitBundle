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

/**
 * One invoice page (contract §6, ≤ 12 queries): the row, the lines, the tax groups (frozen on an issued invoice,
 * computed on a draft), the customer snapshot and references, the issuer snapshot (the IBAN masked), the rate and EUR
 * figures, the texts and mentions, the deliveries.
 */
final readonly class InvoiceDetail
{
    /**
     * @param list<InvoiceLineView>       $lines
     * @param list<TaxGroupTotal>         $groups
     * @param array<string, string|null>|null $issuer issuer snapshot (field => value; `iban` masked)
     * @param list<string>                $mentions
     * @param list<DeliveryView>          $deliveries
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
    ) {
    }
}
