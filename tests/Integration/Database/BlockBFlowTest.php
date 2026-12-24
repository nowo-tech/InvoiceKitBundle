<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Nowo\InvoiceKitBundle\Application\Access\SessionCaller;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Application\Input\RectificationInput;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Application\ProformaService;
use Nowo\InvoiceKitBundle\Application\ProformaServiceInterface;
use Nowo\InvoiceKitBundle\Application\RectificationService;
use Nowo\InvoiceKitBundle\Application\RectificationServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Enum\ViesStatus;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceRectified;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceFilter;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceLineView;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceView;
use Nowo\InvoiceKitBundle\Domain\Read\IssuedInvoiceRecord;
use Nowo\InvoiceKitBundle\Domain\Read\IssueOutcome;
use Nowo\InvoiceKitBundle\Domain\Read\RectifyingInvoiceView;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceLine;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestDoubles;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestSeriesProvider;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\Host;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitRetryEvent;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function end;

/**
 * Block B end to end (InvoiceKit 0.4.0): rectifying invoices (by differences and full, the cumulative limit, the
 * refusals, the record for the issue participant, the audit and the event), pro-formas (issue without participant,
 * conversion, withdrawal), the VIES check and the intra-EU reverse charge, the IRPF withholding and the recargo de
 * equivalencia.
 */
final class BlockBFlowTest extends InvoiceTestCase
{
    public function testRectificationByDifferences(): void
    {
        $this->kit();
        $this->issuer();
        $original = $this->draft();
        self::assertSame('F2026-00001', $this->issue($original)->number);
        /** @var list<InvoiceRectified> $events */
        $events = [];
        $this->inner(EventDispatcherInterface::class)->addListener(InvoiceRectified::class, static function (InvoiceRectified $event) use (&$events): void {
            $events[] = $event;
        });

        $draft = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R1, null, [new DraftLineInput('Discount', 10_000, -2_000, 210_000)], 'Agreed discount'));
        self::assertSame(DocumentType::Rectifying, $draft->type);
        self::assertSame(-2_420, $draft->totalMinor);
        $detail = $this->reader()->get($draft->id);
        self::assertSame('F2026-00001', $detail->rectifies?->number);
        self::assertSame(RectificationKind::Differences, $detail->rectifies->kind);
        self::assertSame(RectificationCause::R1, $detail->rectifies->cause);
        self::assertSame($original, $detail->rectifies->invoiceId);
        self::assertSame('Agreed discount', $detail->customerNotes);
        // The original's customer stays: a rectifying draft refuses another one, its currency and its tax choices.
        try {
            $this->drafts()->update($draft->id, new DraftInput(customer: self::customer('ES', '28002')), $this->version($draft->id));
            self::fail('The customer of a rectifying draft is fixed.');
        } catch (InvalidInputException $e) {
            self::assertSame(['customer' => 'error.rectifying_fixed'], $e->errors);
        }
        $this->drafts()->update($draft->id, new DraftInput(lines: [new DraftLineInput('Discount', 10_000, -2_000, 210_000), new DraftLineInput('Return', 10_000, -1_000, 210_000)]), $this->version($draft->id));

        $outcome = $this->issue($draft->id);
        self::assertSame('R2026-00001', $outcome->number);
        $original_ = $this->reader()->get($original);
        self::assertSame(Lifecycle::RectifiedPartially, $original_->invoice->lifecycle);
        self::assertSame(12_100 - 3_630, $original_->invoice->outstandingMinor);
        self::assertCount(1, $original_->rectifiedBy);
        self::assertSame('R2026-00001', $original_->rectifiedBy[0]->number);
        self::assertSame(-3_630, $original_->rectifiedBy[0]->total->minor);
        self::assertSame(Lifecycle::Issued, $original_->rectifiedBy[0]->lifecycle);
        $issued = $this->reader()->get($draft->id);
        self::assertSame(0, $issued->invoice->outstandingMinor);
        self::assertSame(Lifecycle::Issued, $issued->invoice->lifecycle);

        $record = $this->lastRecord();
        self::assertSame(DocumentType::Rectifying, $record->type);
        self::assertSame('I', $record->rectificationKind);
        self::assertSame(RectificationCause::R1, $record->rectificationCause);
        self::assertCount(1, $record->rectifiedInvoices);
        self::assertSame('F2026-00001', $record->rectifiedInvoices[0]->number);
        self::assertSame('2026-11-29', $record->rectifiedInvoices[0]->issueDate->value);
        self::assertSame(-3_630, $record->totalMinor);
        self::assertNull($this->st()->participations[0]->rectificationKind);

        $audit = $this->audit('invoice.rectified');
        self::assertCount(1, $audit);
        self::assertSame($draft->id, $audit[0]->invoiceId);
        self::assertSame('R2026-00001', $audit[0]->number);
        self::assertSame(['original' => $original, 'original_number' => 'F2026-00001', 'kind' => 'differences', 'cause' => 'R1'], $audit[0]->data);
        self::assertCount(1, $events);
        self::assertSame($original, $events[0]->originalId);
        self::assertSame('F2026-00001', $events[0]->originalNumber);
        self::assertSame(Lifecycle::RectifiedPartially, $events[0]->originalLifecycle);
        self::assertSame(RectificationKind::Differences, $events[0]->kind);

        // Over the cumulative limit: refused at the issue, nothing drawn; a rectifying invoice is not rectifiable.
        $over = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R4, null, [new DraftLineInput('Too much', 10_000, -9_000, 210_000)]));
        try {
            $this->issue($over->id);
            self::fail('The cumulative limit holds.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::RECTIFICATION_LIMIT, $e->inputCode);
        }
        self::assertSame(Lifecycle::Draft, $this->reader()->get($over->id)->invoice->lifecycle);
        try {
            $this->rectification()->createDraft(new InvoiceId($draft->id), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
            self::fail('A rectifying invoice cannot be rectified in v1.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::NOT_RECTIFIABLE, $e->inputCode);
        }
        try {
            $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R1, null, null, "\x01"));
            self::fail('Customer notes are text.');
        } catch (InvalidInputException $e) {
            self::assertSame(['customer_notes' => 'error.text'], $e->errors);
        }
        try {
            $this->rectification()->createDraft(new InvoiceId($over->id), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
            self::fail('A rectifying draft is not rectifiable.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::NOT_RECTIFIABLE, $e->inputCode);
        }
        try {
            $this->rectification()->createDraft(new InvoiceId($this->draft()), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
            self::fail('A draft is not rectifiable.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        $next = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R4, null, [new DraftLineInput('Last', 10_000, -1_000, 210_000)]));
        self::assertSame('R2026-00002', $this->issue($next->id)->number);
    }

    public function testFullRectificationVoidsTheOriginal(): void
    {
        $this->kit();
        $this->issuer();
        $original = $this->draft(null, [new DraftLineInput('Consulting', 15_000, 3_333, 210_000, supplyKind: SupplyKind::Services, discountMinor: 333), new DraftLineInput('Book', 10_000, 2_000, 40_000, supplyKind: SupplyKind::Goods)]);
        $this->issue($original);
        $total = $this->reader()->get($original)->invoice->totalMinor;

        $draft = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Full, RectificationCause::R2));
        self::assertSame(-$total, $draft->totalMinor);
        $lines = $this->reader()->get($draft->id)->lines;
        self::assertSame([-3_333, -2_000], array_column(array_map(static fn (InvoiceLineView $l): array => ['p' => $l->unitPriceMinor], $lines), 'p'));
        self::assertSame(-333, $lines[0]->discountMinor);
        try {
            $this->drafts()->update($draft->id, new DraftInput(lines: [new DraftLineInput('Other', 10_000, -100, 210_000)]), $this->version($draft->id));
            self::fail('A full rectifying draft keeps the original lines.');
        } catch (InvalidInputException $e) {
            self::assertSame(['lines' => 'error.rectifying_full_lines'], $e->errors);
        }
        try {
            $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Full, RectificationCause::R2, null, [new DraftLineInput('Other', 10_000, -100, 210_000)]));
            self::fail('A full rectifying draft takes no lines.');
        } catch (InvalidInputException $e) {
            self::assertSame(['lines' => 'error.rectifying_full_lines'], $e->errors);
        }
        $this->drafts()->update($draft->id, new DraftInput(customerNotes: 'Cancelled order'), $this->version($draft->id));

        $this->issue($draft->id);
        $detail = $this->reader()->get($original);
        self::assertSame(Lifecycle::Voided, $detail->invoice->lifecycle);
        self::assertSame(0, $detail->invoice->outstandingMinor);
        self::assertSame('full', $this->audit('invoice.rectified')[0]->data['kind']);
        self::assertSame('R2', $this->lastRecord()->rectificationCause?->value);
        try {
            $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R4));
            self::fail('A voided invoice is fully rectified.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::RECTIFICATION_LIMIT, $e->inputCode);
        }
        // A draft made before the original was voided is refused at its issue.
        self::assertNotEmpty($this->reader()->get($draft->id)->invoice->number);
    }

    public function testRectifyingDraftOfAVoidedOriginalIsRefusedAtTheIssue(): void
    {
        $this->kit();
        $this->issuer();
        $original = $this->draft();
        $this->issue($original);
        $late = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R4, null, [new DraftLineInput('Late', 10_000, -100, 210_000)]));
        $full = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
        $this->issue($full->id);
        try {
            $this->issue($late->id);
            self::fail('The original is voided.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::RECTIFICATION_LIMIT, $e->inputCode);
        }
        self::assertSame(Lifecycle::Draft, $this->reader()->get($late->id)->invoice->lifecycle);
        // The rectifying draft of a full one stays editable in its notes only; it can be deleted.
        $this->drafts()->delete($late->id, $this->version($late->id));
        self::assertSame([], array_values(array_filter($this->reader()->get($original)->rectifiedBy, static fn (RectifyingInvoiceView $r): bool => $r->lifecycle === Lifecycle::Draft)));
    }

    public function testProformaIssueConversionAndWithdrawal(): void
    {
        $this->kit();
        $this->issuer();
        $ref                                     = new CustomerRef('crm.company', '7');
        $this->st()->customers[$ref->toString()] = self::customer();
        $proforma                                = $this->drafts()->createBlank(new DraftInput(customerRef: $ref, lines: [new DraftLineInput('Estimate', 10_000, 10_000, 210_000)], type: DocumentType::Proforma));
        $outcome                                 = $this->issue($proforma);
        self::assertSame('P2026-00001', $outcome->number);
        self::assertSame([], $this->st()->participations);
        $view = $this->reader()->get($proforma)->invoice;
        self::assertSame(DocumentType::Proforma, $view->type);
        self::assertSame(0, $view->outstandingMinor);
        $counts = $this->reader()->counts($ref);
        self::assertSame(['issued' => 1], $counts->byLifecycle);
        self::assertSame([], $counts->byPayment);
        self::assertSame([], $counts->amounts);

        $invoice = $this->proformas()->convertToInvoice(new InvoiceId($proforma));
        self::assertSame(DocumentType::Invoice, $invoice->type);
        self::assertSame(Lifecycle::Draft, $invoice->lifecycle);
        self::assertSame(12_100, $invoice->totalMinor);
        $converted = $this->reader()->get($proforma);
        self::assertSame(Lifecycle::Converted, $converted->invoice->lifecycle);
        self::assertSame($invoice->id, $converted->convertedInvoiceId);
        self::assertSame($proforma, $this->reader()->get($invoice->id)->proformaId);
        self::assertSame('F2026-00001', $this->issue($invoice->id)->number);
        self::assertSame(['invoice' => $invoice->id], $this->audit('invoice.proforma.converted')[0]->data);
        try {
            $this->proformas()->convertToInvoice(new InvoiceId($proforma));
            self::fail('A converted pro-forma is not converted again.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        try {
            $this->proformas()->withdraw(new InvoiceId($proforma));
            self::fail('A converted pro-forma is not withdrawn.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        try {
            $this->rectification()->createDraft(new InvoiceId($proforma), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
            self::fail('A pro-forma is not rectifiable.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::NOT_RECTIFIABLE, $e->inputCode);
        }

        $other = $this->drafts()->createBlank(new DraftInput(customer: self::customer(), lines: [new DraftLineInput('Estimate', 10_000, 5_000, 210_000)], type: DocumentType::Proforma));
        $this->issue($other);
        $this->proformas()->withdraw(new InvoiceId($other));
        self::assertSame(Lifecycle::Withdrawn, $this->reader()->get($other)->invoice->lifecycle);
        self::assertCount(1, $this->audit('invoice.proforma.withdrawn'));
        try {
            $this->proformas()->convertToInvoice(new InvoiceId($other));
            self::fail('A withdrawn pro-forma is not converted.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        try {
            $this->proformas()->withdraw(new InvoiceId($invoice->id));
            self::fail('An invoice is not withdrawn.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        try {
            $this->drafts()->createBlank(new DraftInput(type: DocumentType::Rectifying));
            self::fail('A rectifying draft is made from its original.');
        } catch (InvalidInputException $e) {
            self::assertSame(['type' => 'error.document_type'], $e->errors);
        }
    }

    public function testViesDecidesTheReverseCharge(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->vies = ViesStatus::Valid;
        $id               = $this->draft(new DraftInput(customer: self::french(), lines: [new DraftLineInput('Consulting', 10_000, 10_000, 210_000), new DraftLineInput('Machine', 10_000, 5_000, 210_000, supplyKind: SupplyKind::Goods)]));
        self::assertSame(['FR:40303265045'], $this->st()->viesChecks);
        $draft = $this->reader()->get($id);
        self::assertSame(TaxScenario::IntraEuB2b, $draft->scenario);
        self::assertSame(0, $draft->invoice->taxMinor);
        self::assertSame(ViesStatus::Valid, $draft->vies?->status);

        $this->issue($id);
        $issued = $this->reader()->get($id);
        self::assertSame(TaxScenario::IntraEuB2b, $issued->scenario);
        self::assertSame([TaxCategory::ReverseCharge, TaxCategory::ReverseCharge], [$issued->groups[0]->category, $issued->groups[1]->category]);
        self::assertSame([TaxCategory::ReverseCharge, TaxCategory::ReverseCharge], [$issued->lines[0]->taxCategory, $issued->lines[1]->taxCategory]);
        self::assertCount(2, $issued->mentions);
        self::assertSame(TaxScenario::IntraEuB2b, $this->lastRecord()->scenario);
        self::assertCount(2, $this->st()->viesChecks);

        // The answer changed between the draft and the issue: refused unless confirmed (and the confirmation audited).
        $changed          = $this->draft(new DraftInput(customer: self::french(), lines: [new DraftLineInput('Consulting', 10_000, 10_000, 210_000)]));
        $this->st()->vies = ViesStatus::Invalid;
        try {
            $this->issue($changed);
            self::fail('The VIES answer changed.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::VIES_CHANGED, $e->inputCode);
        }
        $outcome = $this->issuerService()->issue($changed, $this->version($changed), new IssueOptions(false, true));
        self::assertSame([], $outcome->warnings);
        self::assertTrue($this->reader()->get($changed)->viesOverridden);
        self::assertSame(TaxScenario::IntraEuB2b, $this->reader()->get($changed)->scenario);
        $overridden = $this->audit('invoice.vies_overridden');
        self::assertCount(1, $overridden);
        self::assertSame(['status' => 'invalid'], $overridden[0]->data);

        // Unavailable on the draft and at the issue: domestic VAT with a warning, or the reverse charge when confirmed.
        $this->st()->vies = new RuntimeException('VIES down');
        $domestic         = $this->draft(new DraftInput(customer: self::french(), lines: [new DraftLineInput('Consulting', 10_000, 10_000, 210_000)]));
        self::assertSame(TaxScenario::Domestic, $this->reader()->get($domestic)->scenario);
        self::assertSame(ViesStatus::Unavailable, $this->reader()->get($domestic)->vies?->status);
        self::assertSame(['vies_unavailable'], $this->issue($domestic)->warnings);
        self::assertSame(2_100, $this->reader()->get($domestic)->invoice->taxMinor);
        $confirmed = $this->draft(new DraftInput(customer: self::french(), lines: [new DraftLineInput('Consulting', 10_000, 10_000, 210_000)]));
        $this->issuerService()->issue($confirmed, $this->version($confirmed), new IssueOptions(false, true));
        self::assertSame(TaxScenario::IntraEuB2b, $this->reader()->get($confirmed)->scenario);
        // A valid answer at the issue of a domestic draft (the draft was saved while VIES was down): refused.
        $this->st()->vies = ViesStatus::Unavailable;
        $late             = $this->draft(new DraftInput(customer: self::french(), lines: [new DraftLineInput('Consulting', 10_000, 10_000, 210_000)]));
        $this->st()->vies = ViesStatus::Valid;
        try {
            $this->issue($late);
            self::fail('The VIES answer changed.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::VIES_CHANGED, $e->inputCode);
        }
        // An edit checks again.
        $this->drafts()->update($late, new DraftInput(paymentTerms: '30 days'), $this->version($late));
        self::assertSame(TaxScenario::IntraEuB2b, $this->reader()->get($late)->scenario);
        $this->issue($late);

        // A rectifying invoice keeps its original's treatment, whatever VIES answers now.
        $this->st()->vies = ViesStatus::Invalid;
        $checks           = count($this->st()->viesChecks);
        $rectifying       = $this->rectification()->createDraft(new InvoiceId($id), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
        $this->issue($rectifying->id);
        self::assertSame(TaxScenario::IntraEuB2b, $this->reader()->get($rectifying->id)->scenario);
        self::assertSame(0, $this->reader()->get($rectifying->id)->invoice->taxMinor);
        self::assertCount($checks, $this->st()->viesChecks);
    }

    public function testWithholdingAndRecargo(): void
    {
        $this->kit();
        $this->issuer(new IssuerProfile('Seller SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 1', null, '28013', 'Madrid'), 'Seller', 'seller@example.com', '+34 600', new Iban('ES9121000418450200051332'), 'CAIXESBBXXX', 'Seller SL', 15, null, null, new Percent(150_000)));
        $lines = [new DraftLineInput('Consulting', 10_000, 10_000, 210_000, subjectToWithholding: true), new DraftLineInput('Travel', 10_000, 5_000, 210_000)];
        $id    = $this->draft(new DraftInput(customer: self::customer(), lines: $lines));
        $draft = $this->reader()->get($id);
        self::assertSame(1_500, $draft->withholdingMinor);
        self::assertSame(15_000 + 3_150 - 1_500, $draft->invoice->totalMinor);
        self::assertTrue($draft->withholdingOffered);
        self::assertTrue($draft->lines[0]->subjectToWithholding);

        $this->drafts()->update($id, new DraftInput(withholdingRate: new Percent(70_000), recargo: true), $this->version($id));
        $draft = $this->reader()->get($id);
        self::assertSame(700, $draft->withholdingMinor);
        self::assertSame(70_000, $draft->withholdingRateE4);
        self::assertSame(780, $draft->surchargeMinor);
        self::assertTrue($draft->recargo);
        self::assertTrue($draft->recargoChoice);
        self::assertSame(15_000 + 3_150 + 780 - 700, $draft->invoice->totalMinor);
        $this->issue($id);
        $issued = $this->reader()->get($id);
        self::assertSame(780, $issued->surchargeMinor);
        self::assertSame(52_000, $issued->groups[0]->surchargeRateE4);
        self::assertSame(15_000 + 3_150 + 780 - 700, $issued->invoice->outstandingMinor);

        // No withholding for a consumer; the recargo from the customer's flag.
        $consumer = new CustomerSnapshot('Ana', new PostalAddress('ES', 'Calle 2', null, '28001', 'Madrid'), null, null, CustomerKind::Consumer, true, true);
        $other    = $this->reader()->get($this->draft(new DraftInput(customer: $consumer, lines: $lines)));
        self::assertSame(0, $other->withholdingMinor);
        self::assertFalse($other->withholdingOffered);
        self::assertSame(780, $other->surchargeMinor);
        self::assertNull($other->recargoChoice);

        // The rectifying invoice of a withheld invoice withholds the same rate on its negated lines.
        $rectifying = $this->rectification()->createDraft(new InvoiceId($id), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
        self::assertSame(-$issued->invoice->totalMinor, $rectifying->totalMinor);
        $this->issue($rectifying->id);
        self::assertSame(-700, $this->reader()->get($rectifying->id)->withholdingMinor);
    }

    public function testRectifyingIssueRefusesAnOriginalThatLeftTheRectifiableStates(): void
    {
        $this->kit();
        $this->issuer();
        $original = $this->draft();
        $this->issue($original);
        $draft = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R4, null, [new DraftLineInput('Fix', 10_000, -100, 210_000)]));
        // Block C cancels issued invoices; a cancelled original is not rectifiable any more (409 INV_002).
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement("UPDATE nowo_invoice SET lifecycle = 'cancelled' WHERE id = ?", [$original]);
        try {
            $this->issue($draft->id);
            self::fail('A cancelled original is not rectifiable.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        self::assertSame(Lifecycle::Draft, $this->reader()->get($draft->id)->invoice->lifecycle);
    }

    public function testConcurrentConversionIsRefusedUnderTheProformaLock(): void
    {
        $a       = $this->boot(['series' => ['provider' => TestSeriesProvider::class]], Host::standard());
        $this->c = $a;
        $this->issuer();
        $proforma = $this->drafts()->createBlank(new DraftInput(customer: self::customer(), lines: [new DraftLineInput('Estimate', 10_000, 10_000, 210_000)], type: DocumentType::Proforma));
        $this->issue($proforma);
        $b = $this->boot(['series' => ['provider' => TestSeriesProvider::class]], Host::standard(), [], false);
        // A's first conversion attempt fails at its first flush (the new draft); before its replay B converts.
        $failed = new class {
            public bool $done = false;

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if (!$this->done && $entity instanceof Invoice) {
                        $this->done = true;

                        throw new LockWaitTimeoutException(new class('Lock wait timeout exceeded', 'HY000', 1205) extends AbstractException {}, null);
                    }
                }
            }
        };
        $em = $a->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getEventManager()->addEventListener(Events::onFlush, $failed);
        $other = null;
        $this->inner(EventDispatcherInterface::class)->addListener(WriteUnitRetryEvent::class, function () use ($b, $proforma, &$other): void {
            $other ??= $this->service($b, ProformaServiceInterface::class)->convertToInvoice(new InvoiceId($proforma))->id;
        });
        try {
            $this->proformas()->convertToInvoice(new InvoiceId($proforma));
            self::fail('The pro-forma was converted meanwhile.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        self::assertTrue($failed->done);
        $detail = $this->reader()->get($proforma);
        self::assertSame(Lifecycle::Converted, $detail->invoice->lifecycle);
        self::assertSame($other, $detail->convertedInvoiceId);
        // Only B's invoice draft exists: A's insert was rolled back with its refusal.
        self::assertEquals(2, $em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_invoice'));
    }

    public function testAFullRectificationAfterAnIncreaseIsRefused(): void
    {
        $this->kit();
        $this->issuer();
        $original = $this->draft();
        $this->issue($original);
        // A full draft made while the original is untouched, then an increase issued: the full one is refused under
        // the original's lock at its issue, and a new full draft is refused at once.
        $early = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
        $raise = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R4, null, [new DraftLineInput('Extra', 10_000, 1_000, 210_000)]));
        $this->issue($raise->id);
        self::assertSame(12_100 + 1_210, $this->reader()->get($original)->invoice->outstandingMinor);
        foreach ([fn (): IssueOutcome => $this->issue($early->id), fn (): InvoiceView => $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Full, RectificationCause::R1))] as $attempt) {
            try {
                $attempt();
                self::fail('A full rectifying invoice negates an original never rectified.');
            } catch (InvalidInputException $e) {
                self::assertSame(InvalidInputException::RECTIFICATION_LIMIT, $e->inputCode);
                self::assertSame(['kind' => 'error.rectification_full_partial'], $e->errors);
            }
        }
        self::assertSame(Lifecycle::Draft, $this->reader()->get($early->id)->invoice->lifecycle);
        // The copies bound to a caller (the API and MCP operations) answer the same.
        $caller = $this->inner(SessionCaller::class);
        try {
            $this->service($this->c, RectificationService::class)->as($caller)->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
            self::fail('Refused for a bound caller too.');
        } catch (InvalidInputException $e) {
            self::assertSame(['kind' => 'error.rectification_full_partial'], $e->errors);
        }
        try {
            $this->service($this->c, ProformaService::class)->as($caller)->withdraw(new InvoiceId($original));
            self::fail('An invoice is not withdrawn.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        self::assertSame(Lifecycle::RectifiedPartially, $this->reader()->get($original)->invoice->lifecycle);
        // By differences the whole remainder voids it, with nothing owed.
        $rest = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R4, null, [new DraftLineInput('All', 10_000, -11_000, 210_000)]));
        $this->issue($rest->id);
        $voided = $this->reader()->get($original)->invoice;
        self::assertSame(Lifecycle::Voided, $voided->lifecycle);
        self::assertSame(0, $voided->outstandingMinor);
        // Annulled, not paid: `unpaid` stays, and the payment buckets leave it out.
        self::assertSame(PaymentStatus::Unpaid, $voided->payment);
    }

    public function testPaymentsOfRectifyingInvoicesAndOriginals(): void
    {
        $this->kit();
        $this->issuer();
        $ref                                     = new CustomerRef('crm.company', '9');
        $this->st()->customers[$ref->toString()] = self::customer();
        $original                                = $this->drafts()->createBlank(new DraftInput(customerRef: $ref, lines: [new DraftLineInput('Consulting', 10_000, 10_000, 210_000)]));
        $this->issue($original);
        $part = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R1, null, [new DraftLineInput('Fix', 10_000, -4_000, 210_000)]));
        $this->issue($part->id);
        // The rectifying invoice is in no payment bucket nor in the payment filter; the original stays unpaid.
        $counts = $this->reader()->counts($ref);
        self::assertEquals(['rectified_partially' => 1, 'issued' => 1], $counts->byLifecycle);
        self::assertSame(['unpaid' => 1], $counts->byPayment);
        $unpaid = $this->reader()->list(new InvoiceListQuery(new InvoiceFilter(payments: [PaymentStatus::Unpaid])));
        self::assertSame([$original], array_map(static fn (InvoiceView $v): string => $v->id, $unpaid->items));
        $rest = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R1, null, [new DraftLineInput('Rest', 10_000, -6_000, 210_000)]));
        $this->issue($rest->id);
        self::assertSame([], $this->reader()->counts($ref)->byPayment);
        self::assertSame(0, $this->reader()->list(new InvoiceListQuery(new InvoiceFilter(payments: [PaymentStatus::Unpaid])))->total);
    }

    public function testProformasAndVoidedInvoicesNeverCountAgainstTheirSource(): void
    {
        $this->kit();
        $this->issuer();
        $source                                   = new SourceRef('test.quote', 'q9');
        $this->st()->sources[$source->toString()] = new SourceDocument($source, Currency::of('EUR'), 'Quote 9', [new SourceLine('Line', 10_000, 10_000, 210_000)], 12_100);
        $proforma                                 = $this->drafts()->createFromSource($source, new DraftInput(customer: self::customer(), type: DocumentType::Proforma));
        $this->issue($proforma);
        $ledger = $this->reader()->sourceLedger($source);
        self::assertSame(0, $ledger->issuedTotalMinor);
        self::assertSame(0, $ledger->draftTotalMinor);
        self::assertCount(1, $ledger->invoices);
        // The invoice made from it: no over-invoicing prompt, no false audit.
        $invoice = $this->proformas()->convertToInvoice(new InvoiceId($proforma));
        self::assertSame(12_100, $this->reader()->sourceLedger($source)->draftTotalMinor);
        self::assertSame([], $this->issue($invoice->id)->warnings);
        self::assertSame([], $this->audit('invoice.over_invoicing_confirmed'));
        self::assertSame(12_100, $this->reader()->sourceLedger($source)->issuedTotalMinor);
        // Fully rectified, it counts 0: the source is invoiced again without a prompt.
        $full = $this->rectification()->createDraft(new InvoiceId($invoice->id), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
        $this->issue($full->id);
        self::assertSame(0, $this->reader()->sourceLedger($source)->issuedTotalMinor);
        $again = $this->drafts()->createFromSource($source, new DraftInput(customer: self::customer()));
        self::assertSame([], $this->issue($again)->warnings);
        self::assertSame([], $this->audit('invoice.over_invoicing_confirmed'));
        // Over the source on top of it: prompted as before.
        $more = $this->drafts()->createFromSource($source, new DraftInput(customer: self::customer()));
        try {
            $this->issue($more);
            self::fail('Over-invoicing asks for a confirmation.');
        } catch (InvalidInputException $e) {
            self::assertSame(['confirm_over_invoicing' => 'error.over_invoicing'], $e->errors);
        }
    }

    public function testRectifyingInvoicesUseTheOriginalsCatalogueAndFrozenLines(): void
    {
        $this->kit(['tax' => ['rate_catalogue' => TestDoubles::class]]);
        $this->issuer();
        $shop     = new CustomerSnapshot('Tienda SL', new PostalAddress('ES', 'Calle 1', null, '28001', 'Madrid'), new TaxId('B12345674', 'ES'), null, CustomerKind::Business, false, true);
        $original = $this->draft(new DraftInput(customer: $shop, lines: [new DraftLineInput('Goods', 10_000, 10_000, 210_000, supplyKind: SupplyKind::Goods)]));
        $this->issue($original);
        $issued = $this->reader()->get($original)->invoice;
        self::assertSame(10_000 + 2_100 + 520, $issued->totalMinor);
        // The issue froze the applied recargo rate on the line.
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertEquals(52_000, $em->getConnection()->fetchOne('SELECT surcharge_rate_e4 FROM nowo_invoice_line WHERE invoice_id = ?', [$original]));
        // A month later the general rate is 22 % (recargo 6.2 %): the original's rate is unknown today.
        $clock = $this->c->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('+20 days');
        $this->st()->rateChangeOn = '2026-12-01';
        $part                     = $this->rectification()->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R1, null, [new DraftLineInput('Fix', 10_000, -1_000, 210_000, supplyKind: SupplyKind::Goods)]));
        self::assertSame(-(1_000 + 210 + 52), $part->totalMinor);
        $this->issue($part->id);
        $other = $this->draft(new DraftInput(customer: $shop, lines: [new DraftLineInput('Goods', 10_000, 10_000, 220_000, supplyKind: SupplyKind::Goods)]));
        self::assertSame(10_000 + 2_200 + 620, $this->reader()->get($other)->invoice->totalMinor);
        try {
            $this->draft(new DraftInput(customer: $shop, lines: [new DraftLineInput('Goods', 10_000, 10_000, 210_000, supplyKind: SupplyKind::Goods)]));
            self::fail('Today\'s catalogue has no 21 % rate.');
        } catch (InvalidInputException $e) {
            self::assertNotSame([], $e->errors);
        }

        // A full one of another original issued at 21 % negates it exactly, under today's 22 % catalogue.
        $clock->modify('-20 days');
        $this->st()->rateChangeOn = null;
        $whole                    = $this->draft(new DraftInput(customer: $shop, lines: [new DraftLineInput('Goods', 10_000, 10_000, 210_000, supplyKind: SupplyKind::Goods)]));
        $this->issue($whole);
        $clock->modify('+20 days');
        $this->st()->rateChangeOn = '2026-12-01';
        $full                     = $this->rectification()->createDraft(new InvoiceId($whole), new RectificationInput(RectificationKind::Full, RectificationCause::R1));
        self::assertSame(-12_620, $full->totalMinor);
        $this->issue($full->id);
        $voided = $this->reader()->get($whole)->invoice;
        self::assertSame(Lifecycle::Voided, $voided->lifecycle);
        self::assertSame(0, $voided->outstandingMinor);
        $record = $this->lastRecord();
        self::assertSame(-520, $record->surchargeMinor);
        self::assertSame(-12_620, $record->grossMinor());
    }

    public function testTheWithholdingChoiceIsKeptApartFromTheAppliedRate(): void
    {
        $this->kit();
        $this->issuer();
        // Typed while the customer is a consumer (not offered): kept, applied once the customer qualifies.
        $consumer = new CustomerSnapshot('Ana', new PostalAddress('ES', 'Calle 2', null, '28001', 'Madrid'), null, null, CustomerKind::Consumer, true);
        $id       = $this->draft(new DraftInput(customer: $consumer, lines: [new DraftLineInput('Work', 10_000, 10_000, 210_000, subjectToWithholding: true)], withholdingRate: new Percent(70_000), recargo: true));
        $draft    = $this->reader()->get($id);
        self::assertSame(70_000, $draft->withholdingChoiceE4);
        self::assertNull($draft->withholdingRateE4);
        self::assertSame(0, $draft->withholdingMinor);
        // A recargo "yes" counts for a business customer only.
        self::assertSame(0, $draft->surchargeMinor);
        self::assertFalse($draft->recargo);
        $this->drafts()->update($id, new DraftInput(customer: self::customer()), $this->version($id));
        $business = $this->reader()->get($id);
        self::assertSame(70_000, $business->withholdingRateE4);
        self::assertSame(700, $business->withholdingMinor);
        self::assertSame(520, $business->surchargeMinor);
        $outcome = $this->issue($id);
        self::assertSame('F2026-00001', $outcome->number);
        $record = $this->lastRecord();
        self::assertSame(700, $record->withholdingMinor);
        self::assertSame(70_000, $record->withholdingRateE4);
        self::assertSame(10_000 + 2_100 + 520 - 700, $record->totalMinor);
        self::assertSame(10_000 + 2_100 + 520, $record->grossMinor());
    }

    public function testConvertingAnIntraEuProformaReappliesTheScenario(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->vies = ViesStatus::Valid;
        $proforma         = $this->drafts()->createBlank(new DraftInput(customer: self::french(), lines: [new DraftLineInput('Consulting', 10_000, 10_000, 210_000)], type: DocumentType::Proforma));
        $this->issue($proforma);
        // An issued pro-forma keeps its typed lines (no fiscal value); its page shows them reverse charged.
        self::assertSame(TaxCategory::Standard->value, $this->lineCategory($proforma));
        $shown = $this->reader()->get($proforma);
        self::assertSame(TaxCategory::ReverseCharge, $shown->lines[0]->taxCategory);
        self::assertSame(10_000, $shown->invoice->totalMinor);
        $invoice = $this->proformas()->convertToInvoice(new InvoiceId($proforma));
        self::assertSame(10_000, $invoice->totalMinor);
        // VIES no longer answers: the issue refuses the silent change, the draft re-checked becomes domestic 21 %.
        $this->st()->vies = ViesStatus::Unavailable;
        try {
            $this->issue($invoice->id);
            self::fail('The VIES answer changed.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::VIES_CHANGED, $e->inputCode);
        }
        $this->drafts()->update($invoice->id, new DraftInput(), $this->version($invoice->id));
        self::assertSame(12_100, $this->reader()->get($invoice->id)->invoice->totalMinor);
        $this->issue($invoice->id);
        $record = $this->lastRecord();
        self::assertSame(TaxScenario::Domestic, $record->scenario);
        self::assertSame(12_100, $record->totalMinor);
        self::assertSame(TaxCategory::Standard, $record->groups[0]->category);
        self::assertSame(210_000, $record->groups[0]->taxRateE4);
        self::assertSame(TaxCategory::Standard->value, $this->lineCategory($invoice->id));
    }

    public function testConvertingAnExportProformaReappliesTheScenario(): void
    {
        $this->kit();
        $this->issuer();
        $proforma = $this->drafts()->createBlank(new DraftInput(customer: self::customer('US', '10001'), lines: [new DraftLineInput('Consulting', 10_000, 10_000, 210_000)], type: DocumentType::Proforma));
        $this->issue($proforma);
        self::assertSame(TaxCategory::NotSubject, $this->reader()->get($proforma)->lines[0]->taxCategory);
        $invoice = $this->proformas()->convertToInvoice(new InvoiceId($proforma));
        self::assertSame(10_000, $invoice->totalMinor);
        // The invoice's customer becomes a domestic one: the typed 21 % applies again.
        $this->drafts()->update($invoice->id, new DraftInput(customer: self::customer()), $this->version($invoice->id));
        $draft = $this->reader()->get($invoice->id);
        self::assertSame(TaxCategory::Standard, $draft->lines[0]->taxCategory);
        self::assertSame(12_100, $draft->invoice->totalMinor);
        $this->issue($invoice->id);
        self::assertSame(TaxScenario::Domestic, $this->lastRecord()->scenario);
        self::assertSame(12_100, $this->lastRecord()->totalMinor);
    }

    public function testEurCounterValuesOfTheGross(): void
    {
        $this->kit();
        $this->service($this->c, InvoiceSettingsServiceInterface::class)->updateIssuer(new IssuerInput(new IssuerProfile('Seller SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 1', null, '28013', 'Madrid'), iban: new Iban('ES9121000418450200051332'), defaultWithholding: new Percent(150_000))), 0);
        $this->st()->rates['USD'] = new ExchangeRate(Currency::of('USD'), 1_100_000, new DateImmutable('2026-11-29'));
        $id                       = $this->draft(new DraftInput(customer: self::customer(), currency: 'USD', lines: [new DraftLineInput('Work', 10_000, 10_000, 210_000, subjectToWithholding: true)]));
        $this->issue($id);
        $record = $this->lastRecord();
        self::assertSame(1_500, $record->withholdingMinor);
        self::assertNotNull($record->grossEurMinor);
        self::assertNotNull($record->totalEurMinor);
        self::assertSame($record->grossEurMinor - $record->totalEurMinor, $record->withholdingEurMinor());
        self::assertGreaterThan(0, $record->withholdingEurMinor());
        // A euro invoice has no EUR counter-values.
        $euro = $this->draft();
        $this->issue($euro);
        self::assertNull($this->lastRecord()->grossEurMinor);
        self::assertNull($this->lastRecord()->withholdingEurMinor());
    }

    private function lineCategory(string $invoiceId): string
    {
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        $category = $em->getConnection()->fetchOne('SELECT tax_category FROM nowo_invoice_line WHERE invoice_id = ?', [$invoiceId]);
        self::assertIsString($category);

        return $category;
    }

    private function rectification(): RectificationServiceInterface
    {
        return $this->service($this->c, RectificationServiceInterface::class);
    }

    private function proformas(): ProformaServiceInterface
    {
        return $this->service($this->c, ProformaServiceInterface::class);
    }

    private static function french(): CustomerSnapshot
    {
        return new CustomerSnapshot('Acheteur SARL', new PostalAddress('FR', '1 rue de Rivoli', null, '75001', 'Paris'), new TaxId('FR40303265045', 'FR'), 'achat@example.com');
    }

    private function lastRecord(): IssuedInvoiceRecord
    {
        $records = $this->st()->participations;
        $last    = end($records);
        self::assertInstanceOf(IssuedInvoiceRecord::class, $last);

        return $last;
    }

    /**
     * @return list<AuditEntry>
     */
    private function audit(string $action): array
    {
        return array_values(array_filter($this->st()->audit, static fn (AuditEntry $e): bool => $e->action === $action));
    }
}
