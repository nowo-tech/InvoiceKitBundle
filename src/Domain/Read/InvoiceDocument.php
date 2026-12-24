<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;

/**
 * The only input of the document renderer (contract §14): the frozen issuer and customer blocks, number (null on a
 * draft preview), series label, dates, lines, tax groups, totals (formatted with the currency exponent), EUR
 * counter-values and rate, payment instructions (the IBAN in clear only for the render), notes and legal mentions
 * (already translated into the document locale). Block B: the rectified invoice's number and issue date, the cause
 * (`R1` – `R4`) and kind of a rectifying invoice, and the withholding rate (a decimal, null without withholding); the
 * template prints the pro-forma legend from the type.
 */
final readonly class InvoiceDocument
{
    /**
     * @param list<InvoiceDocumentLine> $lines
     * @param list<InvoiceDocumentGroup> $groups
     * @param list<string> $mentions translated legal mentions
     */
    public function __construct(
        public string $invoiceId,
        public DocumentType $type,
        public ?string $number,
        public string $seriesLabel,
        public ?string $issueDate,
        public ?string $operationDate,
        public ?string $dueDate,
        public string $currency,
        public string $locale,
        public IssuerProfile $issuer,
        public CustomerSnapshot $customer,
        public array $lines,
        public array $groups,
        public string $net,
        public string $tax,
        public string $surcharge,
        public ?string $withholding,
        public string $total,
        public ?string $ratePerEur,
        public ?string $taxEur,
        public ?string $totalEur,
        public ?string $paymentTerms,
        public ?string $customerNotes,
        public array $mentions,
        public ?string $legalFooter,
        public ?string $rectifiedNumber = null,
        public ?string $rectifiedIssueDate = null,
        public ?string $rectificationCause = null,
        public ?string $rectificationKind = null,
        public ?string $withholdingRate = null,
    ) {
    }

    /**
     * Whether this is a draft preview (no number yet).
     */
    public function isDraft(): bool
    {
        return $this->number === null;
    }
}
