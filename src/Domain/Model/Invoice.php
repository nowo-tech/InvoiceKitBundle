<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxIdKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\ViesStatus;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Tax\InvoiceTotals;
use Nowo\InvoiceKitBundle\Domain\Tax\Rounding;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceNumber;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\Text;
use Nowo\InvoiceKitBundle\Domain\Value\ViesResult;

/**
 * The invoice aggregate root (table `<prefix>invoice`, contract §7 / §8 / §11). A draft is freely editable and
 * deletable; {@see self::issue()} freezes it. Every fiscal mutator calls {@see self::assertDraft()} and throws
 * {@see InvoiceLockedException} on an issued invoice; only delivery, the stored document and internal notes change
 * afterwards (the persistence guard refuses anything else). Totals are always the calculator's, never the input's.
 * Plain PHP mapped in XML; the version is moved by the domain and compared under the row lock.
 *
 * Block B: a rectifying invoice keeps the original's id, number and issue date (snapshot), the kind and the cause; an
 * issued invoice records each issued rectifying invoice ({@see self::recordRectification()}: the cumulative
 * `rectified_total_minor`, the reduction of the original, is checked against its total and moves it to
 * `rectified_partially` or `voided`); a pro-forma is converted ({@see self::markConverted()}) or withdrawn; the VIES
 * answer, the withholding rate and the recargo choice of a draft are fiscal and frozen at the issue.
 *
 * Block D: {@see self::recordPayment()} and {@see self::reversePayment()} move `paid_minor` (the sum of the live
 * payments), the outstanding amount (`total − rectified − paid`) and the payment status in the same write; the caller
 * holds this row's lock. A payment above the outstanding amount is refused (no customer credit in v1), and so is a
 * refund beyond what was paid. {@see self::markReminded()} records the last reminder step (block D2).
 */
class Invoice
{
    private string $lifecycle;

    private ?string $number = null;

    private ?string $periodKey = null;

    private ?int $sequenceValue = null;

    private ?DateTimeImmutable $issueDate = null;

    private ?DateTimeImmutable $operationDate = null;

    private ?DateTimeImmutable $dueDate = null;

    private ?DateTimeImmutable $issuedAt = null;

    private ?string $issuedBy = null;

    private string $taxScenario;

    private ?string $customerName = null;

    private ?string $customerTaxId = null;

    private ?string $customerTaxIdKey = null;

    private ?string $customerTaxIdKind = null;

    private ?string $customerCountry = null;

    private ?string $customerAddressLine1 = null;

    private ?string $customerAddressLine2 = null;

    private ?string $customerPostalCode = null;

    private ?string $customerCity = null;

    private ?string $customerRegion = null;

    private ?string $customerEmail = null;

    /** The snapshot e-mail lower-cased: the GDPR match key (the snapshot keeps the e-mail as typed). */
    private ?string $customerEmailKey = null;

    private ?string $customerLocale = null;

    private string $customerKind = 'business';

    private bool $customerNaturalPerson = false;

    private bool $customerEquivalenceSurcharge = false;

    /** @var array<string, string|null>|null */
    private ?array $issuerSnapshot = null;

    private ?string $issuerIbanSealed = null;

    private ?string $paymentTerms = null;

    private ?string $customerNotes = null;

    private ?string $legalMentions = null;

    private ?string $internalNotes = null;

    private int $netMinor = 0;

    private int $taxMinor = 0;

    private int $surchargeMinor = 0;

    private ?int $withholdingRateE4 = null;

    private int $withholdingMinor = 0;

    private int $totalMinor = 0;

    private ?int $ratePerEurE6 = null;

    private ?DateTimeImmutable $rateDate = null;

    private ?string $rateSource = null;

    private ?int $netEurMinor = null;

    private ?int $taxEurMinor = null;

    private ?int $surchargeEurMinor = null;

    private ?int $totalEurMinor = null;

    private string $deliveryStatus = 'not_sent';

    private ?DateTimeImmutable $lastSentAt = null;

    private int $sendCount = 0;

    private string $paymentStatus = 'unpaid';

    private int $paidMinor = 0;

    private int $outstandingMinor = 0;

    private int $rectifiedTotalMinor = 0;

    private string $pdfStatus = 'none';

    private ?string $documentHash = null;

    private string $verifactuStatus = 'off';

    private ?DateTimeImmutable $redactedAt = null;

    private int $version = 1;

    private DateTimeImmutable $updatedAt;

    private ?string $sourceType;

    private ?string $sourceId;

    private ?string $customerRefType = null;

    private ?string $customerRefId = null;

    /** The original of a rectifying invoice (an id of this table; no foreign key). */
    private ?string $rectifiesInvoiceId = null;

    /** The original's number (snapshot when the rectifying draft was made). */
    private ?string $rectifiedNumber = null;

    /** The original's issue date (snapshot). */
    private ?DateTimeImmutable $rectifiedIssueDate = null;

    private ?string $rectificationKind = null;

    private ?string $rectificationCause = null;

    /** On an invoice draft made from a pro-forma: the pro-forma. */
    private ?string $proformaId = null;

    /** On a converted pro-forma: the invoice it became. */
    private ?string $convertedInvoiceId = null;

    private ?string $viesStatus = null;

    private ?string $viesConsultationId = null;

    private ?DateTimeImmutable $viesCheckedAt = null;

    /** Reverse charge applied on a failed VIES answer, confirmed at the issue (audited `invoice.vies_overridden`). */
    private bool $viesOverridden = false;

    /** The draft's recargo de equivalencia choice (null: the customer snapshot's flag). */
    private ?bool $recargoOverride = null;

    /**
     * The draft's own withholding choice (e4; null: the issuer's default). `withholdingRateE4` is the rate the last
     * pricing applied (null: none), frozen at the issue.
     */
    private ?int $withholdingChoiceE4 = null;

    /** The last reminder step recorded (block D2; null: none yet; 0 the reminder before the due date, 1… after it). */
    private ?int $lastReminderStep = null;

    /**
     * A new draft.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $documentType,
        private string $seriesKey,
        private string $seriesLabel,
        private string $currency,
        private int $currencyExponent,
        private string $locale,
        private string $createdBy,
        private DateTimeImmutable $createdAt,
        ?SourceRef $source = null,
    ) {
        $this->lifecycle   = Lifecycle::Draft->value;
        $this->taxScenario = TaxScenario::Domestic->value;
        $this->updatedAt   = $createdAt;
        $this->sourceType  = $source?->type;
        $this->sourceId    = $source?->id;
    }

    /**
     * Refuses a fiscal change on an issued invoice.
     *
     * @throws InvoiceLockedException
     */
    public function assertDraft(): void
    {
        if ($this->getLifecycle() !== Lifecycle::Draft) {
            throw new InvoiceLockedException();
        }
    }

    /**
     * Whether the lifecycle allows the action.
     */
    public function allows(InvoiceAction $action): bool
    {
        return $this->getLifecycle()->allowsFor($this->getDocumentType(), $action);
    }

    /**
     * Chooses another series (draft only).
     *
     * @throws InvoiceLockedException
     */
    public function changeSeries(string $key, string $label, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        $this->seriesKey   = $key;
        $this->seriesLabel = $label;
        $this->touch($now);
    }

    /**
     * Sets the customer (draft only): the host reference (null: typed on the draft) and the snapshot (null: none yet).
     *
     * @throws InvoiceLockedException
     */
    public function changeCustomer(?CustomerRef $ref, ?CustomerSnapshot $customer, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        $this->customerRefType              = $ref?->type;
        $this->customerRefId                = $ref?->id;
        $this->customerName                 = $customer?->legalName;
        $this->customerTaxId                = $customer?->taxId?->value;
        $this->customerTaxIdKey             = $customer?->taxId?->key;
        $this->customerTaxIdKind            = $customer?->taxId?->kind->value;
        $this->customerCountry              = $customer?->address->country;
        $this->customerAddressLine1         = $customer?->address->line1;
        $this->customerAddressLine2         = $customer?->address->line2;
        $this->customerPostalCode           = $customer?->address->postalCode;
        $this->customerCity                 = $customer?->address->city;
        $this->customerRegion               = $customer?->address->region;
        $this->customerEmail                = $customer?->email;
        $this->customerEmailKey             = $customer?->email === null ? null : Text::emailKey($customer->email);
        $this->customerLocale               = $customer?->locale;
        $this->customerKind                 = ($customer->kind ?? CustomerKind::Business)->value;
        $this->customerNaturalPerson        = $customer->naturalPerson ?? false;
        $this->customerEquivalenceSurcharge = $customer->equivalenceSurcharge ?? false;
        $this->touch($now);
    }

    /**
     * Changes the header (draft only): currency, document locale, operation and due dates, payment terms and the notes
     * printed for the customer.
     *
     * @throws InvoiceLockedException
     */
    public function changeHeader(string $currency, int $exponent, string $locale, ?DateImmutable $operationDate, ?DateImmutable $dueDate, ?string $paymentTerms, ?string $customerNotes, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        $this->currency         = $currency;
        $this->currencyExponent = $exponent;
        $this->locale           = $locale;
        $this->operationDate    = $operationDate?->toDateTime();
        $this->dueDate          = $dueDate?->toDateTime();
        $this->paymentTerms     = $paymentTerms;
        $this->customerNotes    = $customerNotes;
        $this->touch($now);
    }

    /**
     * Sets the exchange rate of a non-euro invoice (draft only; null: none).
     *
     * @throws InvoiceLockedException
     */
    public function changeRate(?ExchangeRate $rate, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        $this->ratePerEurE6 = $rate?->perEurE6;
        $this->rateDate     = $rate?->date->toDateTime();
        $this->rateSource   = $rate?->source;
        $this->touch($now);
    }

    /**
     * Stores the calculator's totals of the draft's lines under a scenario (draft only).
     *
     * @throws InvoiceLockedException
     */
    public function retotal(TaxScenario $scenario, InvoiceTotals $totals, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        $this->applyTotals($scenario, $totals);
        $this->touch($now);
    }

    /**
     * Freezes the draft (contract §9 step 6): number, issue date, issuer snapshot, legal mentions and the recomputed
     * totals; the document becomes pending; payment fields start unpaid with the total outstanding.
     *
     * The series is the resolved catalogue entry: its current label is snapshotted again (D-20261129-24).
     *
     * @param array<string, string|null> $issuer issuer snapshot (field => value; the IBAN only sealed)
     *
     * @throws InvoiceLockedException
     */
    public function issue(InvoiceNumber $number, InvoiceSeries $series, DateImmutable $issueDate, string $issuedBy, array $issuer, ?string $ibanSealed, ?string $mentions, TaxScenario $scenario, InvoiceTotals $totals, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        $this->applyTotals($scenario, $totals);
        $this->number           = $number->value;
        $this->seriesKey        = $series->key;
        $this->seriesLabel      = $series->label;
        $this->periodKey        = $number->periodKey;
        $this->sequenceValue    = $number->sequence;
        $this->issueDate        = $issueDate->toDateTime();
        $this->issuedAt         = $now;
        $this->issuedBy         = $issuedBy;
        $this->issuerSnapshot   = $issuer;
        $this->issuerIbanSealed = $ibanSealed;
        $this->legalMentions    = $mentions;
        $this->lifecycle        = Lifecycle::Issued->value;
        $this->pdfStatus        = PdfStatus::Pending->value;
        $this->paymentStatus    = PaymentStatus::Unpaid->value;
        $this->paidMinor        = 0;
        // Only an invoice is collected: a rectifying invoice moves its original's outstanding, a pro-forma has none.
        $this->outstandingMinor = $this->getDocumentType() === DocumentType::Invoice ? $totals->totalMinor : 0;
        $this->touch($now);
    }

    /**
     * Makes this draft the rectifying invoice of an issued original (draft of type `rectifying` only): the original's
     * id, number and issue date (snapshot), the kind, the cause and the original's tax scenario (a rectifying invoice
     * keeps its original's tax treatment).
     *
     * @throws InvoiceLockedException not a rectifying draft
     */
    public function markRectifying(string $originalId, string $number, DateImmutable $issueDate, RectificationKind $kind, RectificationCause $cause, TaxScenario $scenario, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        if ($this->getDocumentType() !== DocumentType::Rectifying) {
            throw new InvoiceLockedException();
        }
        $this->rectifiesInvoiceId = $originalId;
        $this->rectifiedNumber    = $number;
        $this->rectifiedIssueDate = $issueDate->toDateTime();
        $this->rectificationKind  = $kind->value;
        $this->rectificationCause = $cause->value;
        $this->taxScenario        = $scenario->value;
        $this->touch($now);
    }

    /**
     * Records an issued rectifying invoice of this invoice (block B, FR-021; the caller holds this row's lock): the
     * reduction (`rectified_total_minor`, minus the rectifying total) must stay within the total in absolute value
     * (`abs(Σ rectifying totals) ≤ total`, one currency); the outstanding follows (`total − rectified − paid`); the
     * invoice becomes `voided` when the reduction reaches the total or the rectifying invoice is full, else
     * `rectified_partially`. A full rectifying invoice negates the whole original: it is refused once the original was
     * rectified at all (an increase included, else the voided original would still be owed). The payment status only
     * follows the payments (block D, {@see self::derivedPaymentStatus()}): nothing left → `paid`, below zero →
     * `refundable`, still owed → `partially_paid`; an original never paid keeps `unpaid` (a voided one is annulled, not
     * paid: it is left out of the payment buckets and filters). Answers the new lifecycle.
     *
     * @throws InvoiceLockedException not an issued or partially rectified invoice
     * @throws InvalidInputException `INV_014` the limit would be exceeded, or a full one of a rectified original
     */
    public function recordRectification(int $rectifyingTotalMinor, bool $full, DateTimeImmutable $now): Lifecycle
    {
        if (!$this->allows(InvoiceAction::Rectify)) {
            throw new InvoiceLockedException();
        }
        if ($full && !$this->isFullyRectifiable()) {
            throw InvalidInputException::field('kind', 'error.rectification_full_partial', InvalidInputException::RECTIFICATION_LIMIT);
        }
        $reduction = Rounding::add($this->rectifiedTotalMinor, -$rectifyingTotalMinor);
        if (abs($reduction) > $this->totalMinor) {
            throw InvalidInputException::field('lines', 'error.rectification_limit', InvalidInputException::RECTIFICATION_LIMIT);
        }
        $this->rectifiedTotalMinor = $reduction;
        $this->outstandingMinor    = $this->totalMinor - $reduction - $this->paidMinor;
        $this->lifecycle           = ($full || $reduction === $this->totalMinor ? Lifecycle::Voided : Lifecycle::RectifiedPartially)->value;
        $this->paymentStatus       = $this->derivedPaymentStatus()->value;
        $this->touch($now);

        return $this->getLifecycle();
    }

    /**
     * Records a payment (`$amountMinor` > 0) or a refund (< 0) of this invoice (block D, FR-040; the caller holds this
     * row's lock and re-read it under the lock). A payment needs `pay` (an issued or partially rectified invoice) and
     * at most the outstanding amount (no customer credit in v1: 422 `INV_017`); a refund needs `refund` (a voided
     * invoice too) and at most what was paid (422 `INV_018`). `paid`, the outstanding amount and the payment status
     * move in the same write.
     *
     * @throws InvoiceLockedException the lifecycle or the document type allows no payment
     * @throws InvalidInputException `INPUT_001` a zero amount, `INV_017` an overpayment, `INV_018` a refund beyond what was paid
     */
    public function recordPayment(int $amountMinor, DateTimeImmutable $now): void
    {
        if ($amountMinor === 0) {
            throw InvalidInputException::field('amount', 'error.payment_amount');
        }
        if (!$this->allows($amountMinor > 0 ? InvoiceAction::Pay : InvoiceAction::Refund)) {
            throw new InvoiceLockedException();
        }
        if ($amountMinor > 0 && $amountMinor > $this->outstandingMinor) {
            throw InvalidInputException::field('amount', 'error.payment_exceeds_outstanding', InvalidInputException::OVERPAYMENT);
        }
        if ($amountMinor < 0 && -$amountMinor > $this->paidMinor) {
            throw InvalidInputException::field('amount', 'error.refund_exceeds_paid', InvalidInputException::REFUND_LIMIT);
        }
        $this->applyPaid(Rounding::add($this->paidMinor, $amountMinor), $now);
    }

    /**
     * Takes back a voided payment or refund of `$amountMinor` (block D; the caller holds this row's lock). Needs
     * `refund`; the paid amount never goes below zero (422 `INV_018`: void the refunds first). Voiding a refund may
     * leave the invoice `refundable` (the money was not returned after all).
     *
     * @throws InvoiceLockedException the lifecycle or the document type allows no payment change
     * @throws InvalidInputException `INV_018`
     */
    public function reversePayment(int $amountMinor, DateTimeImmutable $now): void
    {
        if (!$this->allows(InvoiceAction::Refund)) {
            throw new InvoiceLockedException();
        }
        $paid = Rounding::add($this->paidMinor, -$amountMinor);
        if ($paid < 0) {
            throw InvalidInputException::field('payment', 'error.void_exceeds_paid', InvalidInputException::REFUND_LIMIT);
        }
        $this->applyPaid($paid, $now);
    }

    /**
     * The payment status the amounts give (block D): nothing paid → `unpaid` (whatever is owed), below zero
     * outstanding → `refundable`, nothing left → `paid`, else `partially_paid`.
     */
    public function derivedPaymentStatus(): PaymentStatus
    {
        return match (true) {
            $this->paidMinor === 0        => PaymentStatus::Unpaid,
            $this->outstandingMinor < 0   => PaymentStatus::Refundable,
            $this->outstandingMinor === 0 => PaymentStatus::Paid,
            default                       => PaymentStatus::PartiallyPaid,
        };
    }

    /**
     * Records the reminder step just claimed (block D2; the caller holds this row's lock). The version does not move:
     * a reminder never makes an open form of a person stale.
     *
     * @throws InvoiceLockedException on a draft
     */
    public function markReminded(int $step, DateTimeImmutable $now): void
    {
        $this->assertIssued();
        $this->lastReminderStep = $step;
        $this->updatedAt        = $now;
    }

    /** The last reminder step recorded (block D2; null: none). */
    public function getLastReminderStep(): ?int
    {
        return $this->lastReminderStep;
    }

    /**
     * Whether this document is in the payment buckets and filters: an issued invoice that is not voided (a rectifying
     * invoice is settled through its original, a pro-forma has nothing to collect, a voided invoice is annulled).
     */
    public function isPayable(): bool
    {
        return $this->getDocumentType() === DocumentType::Invoice && $this->getLifecycle() !== Lifecycle::Voided;
    }

    /**
     * Whether a full rectifying invoice may still rectify this invoice: issued and never rectified (block B, ZPM-1).
     */
    public function isFullyRectifiable(): bool
    {
        return $this->getLifecycle() === Lifecycle::Issued && $this->rectifiedTotalMinor === 0;
    }

    /**
     * What this document still counts as invoiced against its source: an invoice's total less its rectifications
     * (0 once voided); a pro-forma, a rectifying invoice or a draft of another type counts nothing.
     */
    public function invoicedMinor(): int
    {
        return $this->getDocumentType() === DocumentType::Invoice ? $this->totalMinor - $this->rectifiedTotalMinor : 0;
    }

    /**
     * Links an invoice draft to the pro-forma it was made from (draft only).
     *
     * @throws InvoiceLockedException
     */
    public function linkProforma(string $proformaId, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        $this->proformaId = $proformaId;
        $this->touch($now);
    }

    /**
     * Moves an issued pro-forma to `converted`, linked to the invoice draft made from it.
     *
     * @throws InvoiceLockedException not an issued pro-forma
     */
    public function markConverted(string $invoiceId, DateTimeImmutable $now): void
    {
        if (!$this->getLifecycle()->allowsFor($this->getDocumentType(), InvoiceAction::Convert)) {
            throw new InvoiceLockedException();
        }
        $this->lifecycle          = Lifecycle::Converted->value;
        $this->convertedInvoiceId = $invoiceId;
        $this->touch($now);
    }

    /**
     * Moves an issued pro-forma to `withdrawn`.
     *
     * @throws InvoiceLockedException not an issued pro-forma
     */
    public function withdraw(DateTimeImmutable $now): void
    {
        if (!$this->getLifecycle()->allowsFor($this->getDocumentType(), InvoiceAction::Withdraw)) {
            throw new InvoiceLockedException();
        }
        $this->lifecycle = Lifecycle::Withdrawn->value;
        $this->touch($now);
    }

    /**
     * Stores the VIES answer of the draft's customer (null: no check applies) and whether the reverse charge is applied
     * on a failed answer by an explicit confirmation (draft only; frozen at the issue).
     *
     * @throws InvoiceLockedException
     */
    public function recordVies(?ViesResult $result, bool $overridden, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        $this->viesStatus         = $result?->status->value;
        $this->viesConsultationId = $result?->consultationId;
        $this->viesCheckedAt      = $result?->checkedAt;
        $this->viesOverridden     = $result instanceof ViesResult && $overridden;
        $this->touch($now);
    }

    /**
     * Sets the draft's withholding choice (e4; null: the issuer's default) and recargo choice (null: the customer
     * snapshot's flag). Draft only; the totals are recomputed by the caller, which sets the applied rate. The choice is
     * kept apart from the applied rate: a rate typed while withholding is not offered is not lost.
     *
     * @throws InvoiceLockedException
     */
    public function changeTaxChoices(?int $withholdingRateE4, ?bool $recargo, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        $this->withholdingChoiceE4 = $withholdingRateE4;
        $this->recargoOverride     = $recargo;
        $this->touch($now);
    }

    /**
     * Records the stored document's hash: pending or failed → stored. Already stored with the same hash: nothing
     * (idempotent); with another hash, or in any other state: refused (the document of an issued invoice never changes).
     *
     * @throws InvoiceLockedException
     */
    public function markDocumentStored(string $hash, DateTimeImmutable $now): void
    {
        $this->assertIssued();
        $status = $this->getPdfStatus();
        if ($status === PdfStatus::Stored && $this->documentHash === $hash) {
            return;
        }
        if ($status !== PdfStatus::Pending && $status !== PdfStatus::Failed) {
            throw new InvoiceLockedException();
        }
        $this->documentHash = $hash;
        $this->pdfStatus    = PdfStatus::Stored->value;
        $this->touch($now);
    }

    /**
     * Records a failed render (pending only; retried by the render command).
     *
     * @throws InvoiceLockedException
     */
    public function markDocumentFailed(DateTimeImmutable $now): void
    {
        $this->assertIssued();
        if ($this->getPdfStatus() !== PdfStatus::Pending) {
            throw new InvoiceLockedException();
        }
        $this->pdfStatus = PdfStatus::Failed->value;
        $this->touch($now);
    }

    /**
     * Records a send (issued only).
     *
     * @throws InvoiceLockedException on a draft
     */
    public function recordDelivery(DateTimeImmutable $now): void
    {
        $this->assertIssued();
        $this->deliveryStatus = DeliveryStatus::Sent->value;
        $this->lastSentAt     = $now;
        ++$this->sendCount;
        $this->touch($now);
    }

    /**
     * Records the VeriFactu status the issue participant answered (block C; inside the issue unit).
     *
     * @throws InvoiceLockedException on a draft
     */
    public function markVerifactu(VerifactuStatus $status, DateTimeImmutable $now): void
    {
        $this->assertIssued();
        $this->verifactuStatus = $status->value;
        $this->touch($now);
    }

    /**
     * Removes the stored document after the retention period (Q-IK-18): stored → removed, the hash kept as evidence.
     * One of the two exceptions of the immutability guard (with {@see self::redactCustomer()}).
     *
     * @throws InvoiceLockedException not stored
     */
    public function markDocumentRemoved(DateTimeImmutable $now): void
    {
        if ($this->getPdfStatus() !== PdfStatus::Stored) {
            throw new InvoiceLockedException();
        }
        $this->pdfStatus = PdfStatus::Removed->value;
        $this->touch($now);
    }

    /**
     * Redacts the customer snapshot of an issued invoice of a natural person after the retention period (contract §19):
     * the name replaced by a fixed label, address, e-mail and tax id cleared; number, dates and amounts stay. The other
     * exception of the immutability guard (it needs `redacted_at` set in the same flush).
     *
     * @throws InvoiceLockedException a draft, or already redacted
     */
    public function redactCustomer(string $label, DateTimeImmutable $now): void
    {
        $this->assertIssued();
        if ($this->redactedAt instanceof DateTimeImmutable) {
            throw new InvoiceLockedException();
        }
        $this->customerName         = $label;
        $this->customerTaxId        = null;
        $this->customerTaxIdKey     = null;
        $this->customerTaxIdKind    = null;
        $this->customerAddressLine1 = null;
        $this->customerAddressLine2 = null;
        $this->customerPostalCode   = null;
        $this->customerCity         = null;
        $this->customerRegion       = null;
        $this->customerEmail        = null;
        $this->customerEmailKey     = null;
        $this->customerRefType      = null;
        $this->customerRefId        = null;
        $this->redactedAt           = $now;
        $this->touch($now);
    }

    /**
     * Changes the internal notes (any state; never printed).
     */
    public function changeInternalNotes(?string $notes, DateTimeImmutable $now): void
    {
        $this->internalNotes = $notes;
        $this->touch($now);
    }

    /**
     * Forgets the host's customer reference (GDPR erasure of the customer record; the snapshot stays).
     */
    public function forgetCustomerRef(DateTimeImmutable $now): void
    {
        $this->customerRefType = null;
        $this->customerRefId   = null;
        $this->touch($now);
    }

    private function assertIssued(): void
    {
        if ($this->getLifecycle() === Lifecycle::Draft) {
            throw new InvoiceLockedException();
        }
    }

    private function applyTotals(TaxScenario $scenario, InvoiceTotals $totals): void
    {
        $this->taxScenario       = $scenario->value;
        $this->netMinor          = $totals->netMinor;
        $this->taxMinor          = $totals->taxMinor;
        $this->surchargeMinor    = $totals->surchargeMinor;
        $this->withholdingRateE4 = $totals->withholdingRateE4;
        $this->withholdingMinor  = $totals->withholdingMinor;
        $this->totalMinor        = $totals->totalMinor;
        $this->netEurMinor       = $totals->netEurMinor;
        $this->taxEurMinor       = $totals->taxEurMinor;
        $this->surchargeEurMinor = $totals->surchargeEurMinor;
        $this->totalEurMinor     = $totals->totalEurMinor;
    }

    private function applyPaid(int $paid, DateTimeImmutable $now): void
    {
        $this->paidMinor        = $paid;
        $this->outstandingMinor = Rounding::add(Rounding::add($this->totalMinor, -$this->rectifiedTotalMinor), -$paid);
        $this->paymentStatus    = $this->derivedPaymentStatus()->value;
        $this->touch($now);
    }

    private function touch(DateTimeImmutable $now): void
    {
        ++$this->version;
        $this->updatedAt = $now;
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

    /** The document type. */
    public function getDocumentType(): DocumentType
    {
        return DocumentType::from($this->documentType);
    }

    /** The lifecycle. */
    public function getLifecycle(): Lifecycle
    {
        return Lifecycle::from($this->lifecycle);
    }

    /** The series key. */
    public function getSeriesKey(): string
    {
        return $this->seriesKey;
    }

    /** The series label snapshot (D-20261129-24). */
    public function getSeriesLabel(): string
    {
        return $this->seriesLabel;
    }

    /** The number (null while draft). */
    public function getNumber(): ?string
    {
        return $this->number;
    }

    /** The counter's scope (null while draft). */
    public function getPeriodKey(): ?string
    {
        return $this->periodKey;
    }

    /** The counter value (null while draft). */
    public function getSequenceValue(): ?int
    {
        return $this->sequenceValue;
    }

    /** The issue date in the tenant's zone. */
    public function getIssueDate(): ?DateImmutable
    {
        return $this->date($this->issueDate);
    }

    /** The operation date. */
    public function getOperationDate(): ?DateImmutable
    {
        return $this->date($this->operationDate);
    }

    /** The due date. */
    public function getDueDate(): ?DateImmutable
    {
        return $this->date($this->dueDate);
    }

    /** When it was issued. */
    public function getIssuedAt(): ?DateTimeImmutable
    {
        return $this->issuedAt;
    }

    /** Who issued it. */
    public function getIssuedBy(): ?string
    {
        return $this->issuedBy;
    }

    /** The currency code. */
    public function getCurrency(): string
    {
        return $this->currency;
    }

    /** The currency's exponent. */
    public function getCurrencyExponent(): int
    {
        return $this->currencyExponent;
    }

    /** The document locale. */
    public function getLocale(): string
    {
        return $this->locale;
    }

    /** The tax scenario. */
    public function getTaxScenario(): TaxScenario
    {
        return TaxScenario::from($this->taxScenario);
    }

    /** The source, if made from one. */
    public function getSource(): ?SourceRef
    {
        return $this->sourceType !== null && $this->sourceId !== null ? new SourceRef($this->sourceType, $this->sourceId) : null;
    }

    /** The host's customer reference, if picked from one. */
    public function getCustomerRef(): ?CustomerRef
    {
        return $this->customerRefType !== null && $this->customerRefId !== null ? new CustomerRef($this->customerRefType, $this->customerRefId) : null;
    }

    /** The customer snapshot (null while none is set). */
    public function getCustomer(): ?CustomerSnapshot
    {
        if ($this->customerName === null || $this->customerCountry === null) {
            return null;
        }
        $taxId = $this->customerTaxId === null ? null : new TaxId($this->customerTaxId, null, TaxIdKind::tryFrom((string) $this->customerTaxIdKind) ?? TaxIdKind::Other);

        return new CustomerSnapshot(
            $this->customerName,
            new PostalAddress($this->customerCountry, $this->customerAddressLine1, $this->customerAddressLine2, $this->customerPostalCode, $this->customerCity, $this->customerRegion),
            $taxId,
            $this->customerEmail,
            CustomerKind::from($this->customerKind),
            $this->customerNaturalPerson,
            $this->customerEquivalenceSurcharge,
            $this->customerLocale,
        );
    }

    /** The customer name (null while none; the list column). */
    public function getCustomerName(): ?string
    {
        return $this->customerName;
    }

    /** The lower-cased snapshot e-mail (exact match for GDPR export and erasure). */
    public function getCustomerEmailKey(): ?string
    {
        return $this->customerEmailKey;
    }

    /** The customer tax id key (exact match for GDPR export). */
    public function getCustomerTaxIdKey(): ?string
    {
        return $this->customerTaxIdKey;
    }

    /**
     * The issuer snapshot (field => value), null while draft.
     *
     * @return array<string, string|null>|null
     */
    public function getIssuerSnapshot(): ?array
    {
        return $this->issuerSnapshot;
    }

    /** The sealed IBAN of the issuer snapshot. */
    public function getIssuerIbanSealed(): ?string
    {
        return $this->issuerIbanSealed;
    }

    /** The payment terms text. */
    public function getPaymentTerms(): ?string
    {
        return $this->paymentTerms;
    }

    /** The notes printed for the customer. */
    public function getCustomerNotes(): ?string
    {
        return $this->customerNotes;
    }

    /** The legal mentions frozen at issue (translated, one per line). */
    public function getLegalMentions(): ?string
    {
        return $this->legalMentions;
    }

    /** The internal notes (never printed). */
    public function getInternalNotes(): ?string
    {
        return $this->internalNotes;
    }

    /** Σ line bases. */
    public function getNetMinor(): int
    {
        return $this->netMinor;
    }

    /** Σ group taxes. */
    public function getTaxMinor(): int
    {
        return $this->taxMinor;
    }

    /** Σ group recargo. */
    public function getSurchargeMinor(): int
    {
        return $this->surchargeMinor;
    }

    /** The withholding rate the last pricing applied (e4; null: none). */
    public function getWithholdingRateE4(): ?int
    {
        return $this->withholdingRateE4;
    }

    /** The draft's own withholding choice (e4; null: the issuer's default). */
    public function getWithholdingChoiceE4(): ?int
    {
        return $this->withholdingChoiceE4;
    }

    /** The withholding. */
    public function getWithholdingMinor(): int
    {
        return $this->withholdingMinor;
    }

    /** The total. */
    public function getTotalMinor(): int
    {
        return $this->totalMinor;
    }

    /** The exchange rate (null for euro invoices or when none is set). */
    public function getRate(): ?ExchangeRate
    {
        return $this->ratePerEurE6 === null || !$this->rateDate instanceof DateTimeImmutable ? null : new ExchangeRate(Currency::of($this->currency), $this->ratePerEurE6, new DateImmutable($this->rateDate->format('Y-m-d')), $this->rateSource ?? 'manual');
    }

    /** The tax in EUR (non-euro invoices). */
    public function getTaxEurMinor(): ?int
    {
        return $this->taxEurMinor;
    }

    /** The total in EUR (non-euro invoices). */
    public function getTotalEurMinor(): ?int
    {
        return $this->totalEurMinor;
    }

    /** The delivery status. */
    public function getDeliveryStatus(): DeliveryStatus
    {
        return DeliveryStatus::from($this->deliveryStatus);
    }

    /** The last send. */
    public function getLastSentAt(): ?DateTimeImmutable
    {
        return $this->lastSentAt;
    }

    /** How many times it was sent. */
    public function getSendCount(): int
    {
        return $this->sendCount;
    }

    /** The payment status. */
    public function getPaymentStatus(): PaymentStatus
    {
        return PaymentStatus::from($this->paymentStatus);
    }

    /** The outstanding amount. */
    public function getOutstandingMinor(): int
    {
        return $this->outstandingMinor;
    }

    /** The document status. */
    public function getPdfStatus(): PdfStatus
    {
        return PdfStatus::from($this->pdfStatus);
    }

    /** The stored document's hash. */
    public function getDocumentHash(): ?string
    {
        return $this->documentHash;
    }

    /** The VeriFactu status (block C; off). */
    public function getVerifactuStatus(): VerifactuStatus
    {
        return VerifactuStatus::from($this->verifactuStatus);
    }

    /** The version. */
    public function getVersion(): int
    {
        return $this->version;
    }

    /** Who created the draft. */
    public function getCreatedBy(): string
    {
        return $this->createdBy;
    }

    /** When the draft was created. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** The last change. */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** When the customer data was redacted after the retention period. */
    public function getRedactedAt(): ?DateTimeImmutable
    {
        return $this->redactedAt;
    }

    /**
     * The reduction by the issued rectifying invoices (block B): minus the sum of their totals (positive when they
     * reduce this invoice); `abs()` never exceeds the total.
     */
    public function getRectifiedTotalMinor(): int
    {
        return $this->rectifiedTotalMinor;
    }

    /** The original of a rectifying invoice. */
    public function getRectifiesInvoiceId(): ?string
    {
        return $this->rectifiesInvoiceId;
    }

    /** The original's number (snapshot). */
    public function getRectifiedNumber(): ?string
    {
        return $this->rectifiedNumber;
    }

    /** The original's issue date (snapshot). */
    public function getRectifiedIssueDate(): ?DateImmutable
    {
        return $this->date($this->rectifiedIssueDate);
    }

    /** The kind of a rectifying invoice. */
    public function getRectificationKind(): ?RectificationKind
    {
        return $this->rectificationKind === null ? null : RectificationKind::from($this->rectificationKind);
    }

    /** The cause of a rectifying invoice. */
    public function getRectificationCause(): ?RectificationCause
    {
        return $this->rectificationCause === null ? null : RectificationCause::from($this->rectificationCause);
    }

    /** The pro-forma an invoice draft was made from. */
    public function getProformaId(): ?string
    {
        return $this->proformaId;
    }

    /** The invoice a converted pro-forma became. */
    public function getConvertedInvoiceId(): ?string
    {
        return $this->convertedInvoiceId;
    }

    /** The stored VIES answer (null: none applies). */
    public function getVies(): ?ViesResult
    {
        return $this->viesStatus === null || !$this->viesCheckedAt instanceof DateTimeImmutable ? null : new ViesResult(ViesStatus::from($this->viesStatus), $this->viesConsultationId, $this->viesCheckedAt);
    }

    /** Whether the reverse charge was confirmed on a failed VIES answer. */
    public function isViesOverridden(): bool
    {
        return $this->viesOverridden;
    }

    /** Whether the intra-EU B2B reverse charge applies: a valid VIES answer, or a failed one confirmed. */
    public function appliesReverseCharge(): bool
    {
        return $this->viesStatus === ViesStatus::Valid->value || $this->viesOverridden;
    }

    /** The draft's recargo de equivalencia choice (null: the customer snapshot's flag). */
    public function getRecargoOverride(): ?bool
    {
        return $this->recargoOverride;
    }

    /**
     * Whether the recargo de equivalencia applies: the draft's choice, else the customer snapshot's flag. The regime is
     * for retail businesses: a choice of `true` counts for a business customer only (none without a customer, as the
     * pricing).
     */
    public function appliesRecargo(): bool
    {
        $choice = $this->recargoOverride === true && ($this->customerKind !== CustomerKind::Business->value || !$this->getCustomer() instanceof CustomerSnapshot) ? null : $this->recargoOverride;

        return $choice ?? $this->customerEquivalenceSurcharge;
    }

    /** The paid amount: the sum of the live payments and refunds (block D). */
    public function getPaidMinor(): int
    {
        return $this->paidMinor;
    }

    /** The recargo in EUR (non-euro invoices). */
    public function getSurchargeEurMinor(): ?int
    {
        return $this->surchargeEurMinor;
    }

    /** The net in EUR (non-euro invoices). */
    public function getNetEurMinor(): ?int
    {
        return $this->netEurMinor;
    }

    private function date(?DateTimeImmutable $value): ?DateImmutable
    {
        return $value instanceof DateTimeImmutable ? new DateImmutable($value->format('Y-m-d')) : null;
    }
}
