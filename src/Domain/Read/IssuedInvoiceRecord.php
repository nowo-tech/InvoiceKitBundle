<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxGroupTotal;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * An invoice as it is frozen inside the issue unit (contract §9 step 7), the input of the issue participant: tenant,
 * id, type, number, dates, the issuer snapshot fields (no IBAN), the customer snapshot, the tax groups with EUR
 * counter-values, the totals in minor units of the currency and in EUR.
 */
final readonly class IssuedInvoiceRecord
{
    /**
     * @param array<string, string|null> $issuer issuer snapshot fields
     * @param list<TaxGroupTotal>         $groups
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
    ) {
    }
}
