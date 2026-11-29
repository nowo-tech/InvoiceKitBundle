<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceLine;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use RuntimeException;

/**
 * The issue (contract §9, SC-001): gapless numbering, rollbacks returning the number, the chronology guard, the series
 * overlap, the pre-unit checks, the participant, over-invoicing, rate limits.
 */
final class IssueServiceTest extends InvoiceTestCase
{
    public function testNumbersAreGaplessAndAFailedIssueReturnsItsNumber(): void
    {
        $this->kit();
        $this->issuer();
        $numbers = [];
        for ($i = 0; $i < 5; ++$i) {
            $numbers[] = $this->issue($this->draft())->number;
        }
        self::assertSame(['F2026-00001', 'F2026-00002', 'F2026-00003', 'F2026-00004', 'F2026-00005'], $numbers);

        $this->st()->failParticipant = new RuntimeException('participant failed');
        $failed                      = $this->draft();
        try {
            $this->issue($failed);
            self::fail('The participant failure must roll the issue back.');
        } catch (RuntimeException $e) {
            self::assertSame('participant failed', $e->getMessage());
        }
        $this->st()->failParticipant = null;
        $this->st()->verifactu       = VerifactuStatus::Chained;
        $outcome                     = $this->issue($failed);
        self::assertSame('F2026-00006', $outcome->number);
        self::assertSame(VerifactuStatus::Chained, $this->reader()->get($failed)->verifactu);
        self::assertCount(6, $this->st()->participations);
    }

    public function testChronologyGuardRefusesAnEarlierIssueDate(): void
    {
        $this->kit();
        $this->issuer();
        $this->issue($this->draft());
        $this->clock()->modify('-1 day');
        $draft = $this->draft();
        try {
            $this->issue($draft);
            self::fail('INV_013 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::CHRONOLOGY, $e->conflictCode);
        }
    }

    public function testOverlappingSeriesAnswerNumberTakenAndAudit(): void
    {
        $this->kit();
        $this->st()->series = [
            new InvoiceSeries(DocumentType::Invoice, 'alpha', 'Alpha', 'X{NUM}'),
            new InvoiceSeries(DocumentType::Invoice, 'beta', 'Beta', 'X{NUM}'),
            new InvoiceSeries(DocumentType::Invoice, 'alpha', 'Duplicate', 'Y{NUM}'),
            new InvoiceSeries(DocumentType::Proforma, 'gamma', 'Proforma', 'P{NUM}'),
        ];
        $this->st()->defaultSeries = 'beta';
        $this->issuer();
        $a = $this->draft(new DraftInput(customer: self::customer(), seriesKey: 'alpha', lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        self::assertSame('X1', $this->issue($a)->number);
        $b = $this->draft(new DraftInput(customer: self::customer(), lines: [new DraftLineInput('B', 10_000, 100, 210_000)]));
        try {
            $this->issue($b);
            self::fail('INV_005 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::NUMBER_TAKEN, $e->conflictCode);
            self::assertSame(['reason' => 'series_overlap', 'series' => 'beta'], $e->details);
        }
        $actions = array_map(static fn (AuditEntry $entry): string => $entry->action, $this->st()->audit);
        self::assertContains('invoice.number_taken', $actions);
        self::assertSame('Alpha', $this->reader()->get($a)->invoice->seriesLabel);
    }

    public function testIssuerIncompleteAndMissingRate(): void
    {
        $this->kit();
        $draft = $this->draft();
        try {
            $this->issue($draft);
            self::fail('INV_003 expected.');
        } catch (IssuerIncompleteException $e) {
            self::assertSame(IssuerProfile::REQUIRED, $e->missing);
        }
        $this->issuer(new IssuerProfile('Seller', null, null));
        try {
            $this->issue($draft);
            self::fail('INV_003 expected.');
        } catch (IssuerIncompleteException $e) {
            self::assertContains('tax_id', $e->missing);
        }
        $this->issuer();
        $usd = $this->draft(new DraftInput(customer: self::customer(), currency: 'USD', lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        try {
            $this->issue($usd);
            self::fail('INV_003 rate expected.');
        } catch (IssuerIncompleteException $e) {
            self::assertSame(['rate'], $e->missing);
        }
    }

    public function testRatesAreRefetchedForTheIssueDateAndTypedRatesStayManual(): void
    {
        $this->kit();
        $this->issuer();
        $usd                      = Currency::of('USD');
        $this->st()->rates['USD'] = new ExchangeRate($usd, 1_100_000, new DateImmutable('2026-11-29'), 'manual');
        $ecb                      = $this->draft(new DraftInput(customer: self::customer(), currency: 'USD', lines: [new DraftLineInput('A', 10_000, 10_000, 210_000)]));
        self::assertSame('ecb', $this->reader()->get($ecb)->rate?->source);
        $this->clock()->modify('+1 day');
        $this->st()->rates['USD'] = new ExchangeRate($usd, 1_200_000, new DateImmutable('2026-11-30'), 'ecb');
        $this->issue($ecb);
        $detail = $this->reader()->get($ecb);
        self::assertSame(1_200_000, $detail->rate?->perEurE6);
        self::assertSame('2026-11-30', $detail->rate->date->value);
        self::assertNotNull($detail->taxEurMinor);

        $typed = $this->draft(new DraftInput(customer: self::customer(), currency: 'USD', rate: new ExchangeRate($usd, 1_050_000, new DateImmutable('2026-11-01'), 'ecb'), lines: [new DraftLineInput('A', 10_000, 10_000, 210_000)]));
        self::assertSame('manual', $this->reader()->get($typed)->rate?->source);
        $this->issue($typed);
        self::assertSame(1_050_000, $this->reader()->get($typed)->rate->perEurE6);

        // An ecb rate whose port fails keeps the draft's rate.
        $failing = $this->draft(new DraftInput(customer: self::customer(), currency: 'USD', lines: [new DraftLineInput('A', 10_000, 10_000, 210_000)]));
        $this->clock()->modify('+1 day');
        $this->st()->failRates = true;
        $this->issue($failing);
        $this->st()->failRates = false;
        self::assertSame('2026-11-30', $this->reader()->get($failing)->rate?->date->value);

        // An ecb rate whose port no longer answers keeps the draft's rate.
        $kept = $this->draft(new DraftInput(customer: self::customer(), currency: 'USD', lines: [new DraftLineInput('A', 10_000, 10_000, 210_000)]));
        $this->clock()->modify('+1 day');
        unset($this->st()->rates['USD']);
        $this->issue($kept);
        self::assertSame('2026-12-01', $this->reader()->get($kept)->rate?->date->value);
    }

    public function testCustomerRefIsReReadAndMissingIsRefused(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->customers['crm.company:1'] = self::customer();
        $draft                                  = $this->draft(new DraftInput(customerRef: new CustomerRef('crm.company', '1'), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $this->st()->customers['crm.company:1'] = new CustomerSnapshot('Renamed SL', new PostalAddress('ES', 'Calle 2', null, '28002', 'Madrid'), new TaxId('B12345674', 'ES'));
        $this->issue($draft);
        self::assertSame('Renamed SL', $this->reader()->get($draft)->customer?->legalName);

        $other = $this->draft(new DraftInput(customerRef: new CustomerRef('crm.company', '1'), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        unset($this->st()->customers['crm.company:1']);
        try {
            $this->issue($other);
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['customer' => 'error.customer_unknown'], $e->errors);
        }
    }

    public function testIssueChecksCustomerLinesAndCatalogue(): void
    {
        $this->kit();
        $this->issuer();
        $noCustomer = $this->drafts()->createBlank(new DraftInput());
        try {
            $this->issue($noCustomer);
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['customer' => 'error.customer_required', 'lines' => 'error.lines_required'], $e->errors);
        }
        $noTaxId = $this->draft(new DraftInput(customer: new CustomerSnapshot('Buyer', new PostalAddress('ES')), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        try {
            $this->issue($noTaxId);
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['customer.tax_id' => 'error.customer_tax_id_required'], $e->errors);
        }
        $consumer = $this->draft(new DraftInput(customer: new CustomerSnapshot('Person', new PostalAddress('ES'), null, null, CustomerKind::Consumer, true), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        self::assertSame(PdfStatus::Stored, $this->issue($consumer)->pdf);

        // A rate outside the catalogue stored before the issuer existed is refused at issue.
        $this->settings()->updateIssuer(new IssuerInput(self::profile('FR', 'FR40303265045')), $this->settings()->get()->issuerVersion);
        $odd = $this->draft(new DraftInput(customer: self::customer(), lines: [new DraftLineInput('A', 10_000, 100, 200_000)]));
        $this->issuer();
        try {
            $this->issue($odd);
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['lines.0.tax_rate' => 'error.tax_rate_unknown'], $e->errors);
        }
        $negative = $this->draft(new DraftInput(customer: self::customer(), lines: [new DraftLineInput('Refund', 10_000, -100, 210_000)]));
        try {
            $this->issue($negative);
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['lines' => 'error.negative_total'], $e->errors);
        }
    }

    public function testExportScenarioAndMentions(): void
    {
        $this->kit();
        $this->issuer();
        $draft = $this->draft(new DraftInput(customer: self::customer('ES', '38001'), lines: [new DraftLineInput('Goods', 10_000, 100, 210_000, supplyKind: SupplyKind::Goods), new DraftLineInput('Work', 10_000, 100, 210_000)]));
        $this->issue($draft);
        $detail = $this->reader()->get($draft);
        self::assertSame(TaxScenario::Export, $detail->scenario);
        self::assertSame(0, $detail->invoice->taxMinor);
        self::assertCount(2, $detail->mentions);
    }

    public function testOverInvoicingNeedsConfirmation(): void
    {
        $this->kit();
        $this->issuer();
        $ref                                   = new SourceRef('test.quote', 'q1');
        $this->st()->sources[$ref->toString()] = new SourceDocument($ref, Currency::of('EUR'), 'Quote 1', [new SourceLine('Line', 10_000, 10_000, 210_000)], 12_100);
        $this->st()->sources['test.quote:usd'] = new SourceDocument(new SourceRef('test.quote', 'usd'), Currency::of('USD'), 'Quote USD', [new SourceLine('Line', 10_000, 10_000, 210_000)], 1);
        $first                                 = $this->drafts()->createFromSource($ref, new DraftInput(customer: self::customer()));
        self::assertSame([], $this->issue($first)->warnings);
        $second = $this->drafts()->createFromSource($ref, new DraftInput(customer: self::customer()));
        try {
            $this->issue($second);
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['confirm_over_invoicing' => 'error.over_invoicing'], $e->errors);
        }
        self::assertSame(['over_invoicing'], $this->issue($second, true)->warnings);

        // A source in another currency is never over-invoiced; an unknown source type neither.
        $usd = $this->drafts()->createFromSource(new SourceRef('test.quote', 'usd'), new DraftInput(customer: self::customer(), currency: 'EUR'));
        self::assertSame([], $this->issue($usd)->warnings);
    }

    public function testRateLimitAndStaleAndState(): void
    {
        $this->kit(['rate_limits' => ['issue' => ['limit' => 1, 'interval' => '1 hour']]]);
        $this->issuer();
        $draft = $this->draft();
        try {
            $this->issuerService()->issue($draft, 99);
            self::fail('INV_001 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STALE, $e->conflictCode);
        }
        try {
            $this->issue($draft);
            self::fail('Rate limit expected.');
        } catch (RateLimitedException $e) {
            self::assertSame('issue', $e->bucket);
        }
    }

    public function testIssuingTwiceIsNotADraft(): void
    {
        $this->kit();
        $this->issuer();
        $draft = $this->draft();
        $this->issue($draft);
        try {
            $this->issue($draft);
            self::fail('INV_002 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
    }

    public function testIssuerWithoutIbanRenders(): void
    {
        $this->kit();
        $this->issuer(new IssuerProfile('Seller SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 1', null, '28013', 'Madrid')));
        self::assertSame(PdfStatus::Stored, $this->issue($this->draft())->pdf);
        self::assertNull($this->st()->rendered[0]->issuer->iban);
    }

    public function testRenderFailureLeavesTheDocumentFailed(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->failRender = true;
        $draft                  = $this->draft();
        $outcome                = $this->issue($draft);
        self::assertSame(PdfStatus::Failed, $outcome->pdf);
        self::assertSame($this->version($draft), $outcome->version);
    }
}
