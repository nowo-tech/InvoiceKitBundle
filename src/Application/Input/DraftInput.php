<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Input;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;

/**
 * A draft's fields (create and update; contract §6). On update a null field keeps its value, except where a `clear*`
 * flag says otherwise; `$lines` null keeps the lines, a list replaces them as a set. The customer is either typed
 * (`$customer`) or picked from the host (`$customerRef`, snapshotted through the customer port), Q-IK-5. A rate given
 * here is always stored as `manual` whatever its source says (only the host's exchange-rate port gives `ecb`); both are
 * audited (`invoice.rate.set`, the source only).
 *
 * Block B: `$type` may be `invoice` or `proforma` on create (rectifying drafts come from the rectification service);
 * `$withholdingRate` is the IRPF rate of the draft (null: keep the draft's, which starts at the issuer's default; 0 %:
 * none), applied to the lines subject to it when the withholding is offered (a Spanish issuer and a Spanish business
 * customer); `$recargo` the recargo de equivalencia choice (null: keep the draft's, which defaults to the customer
 * snapshot's flag).
 */
final readonly class DraftInput
{
    /**
     * @param list<DraftLineInput>|null $lines
     */
    public function __construct(
        public ?CustomerSnapshot $customer = null,
        public ?CustomerRef $customerRef = null,
        public ?string $seriesKey = null,
        public ?string $currency = null,
        public ?string $locale = null,
        public ?DateImmutable $operationDate = null,
        public ?DateImmutable $dueDate = null,
        public ?string $paymentTerms = null,
        public ?string $customerNotes = null,
        public ?string $internalNotes = null,
        public ?ExchangeRate $rate = null,
        public ?array $lines = null,
        public DocumentType $type = DocumentType::Invoice,
        public bool $clearOperationDate = false,
        public bool $clearRate = false,
        public ?Percent $withholdingRate = null,
        public ?bool $recargo = null,
    ) {
    }
}
