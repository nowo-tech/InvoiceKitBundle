<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceFilter;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesCurrencyTotals;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesUsage;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceLine;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

use function array_map;
use function substr;

/**
 * Reads: list filters and sorts, totals by series (D-20261129-24), series in use, customer counts, source ledger, PDF.
 */
final class ReaderTest extends InvoiceTestCase
{
    public function testListFiltersAndSorts(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->customers['crm.company:1'] = self::customer();
        $this->st()->rates['USD']               = new ExchangeRate(Currency::of('USD'), 1_100_000, new DateImmutable('2026-11-29'));
        $ref                                    = new SourceRef('test.quote', 'q');
        $this->st()->sources[$ref->toString()]  = new SourceDocument($ref, Currency::of('EUR'), 'Q', [new SourceLine('L', 10_000, 100, 210_000)], 121);
        $a                                      = $this->draft(new DraftInput(customerRef: new CustomerRef('crm.company', '1'), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $b                                      = $this->drafts()->createFromSource($ref, new DraftInput(customer: self::customer()));
        $usd                                    = $this->draft(new DraftInput(customer: self::customer(), currency: 'USD', dueDate: new DateImmutable('2026-11-30'), lines: [new DraftLineInput('U', 10_000, 100, 210_000)]));
        $this->issue($a);
        $this->issue($usd);
        $this->clock()->modify('+5 days');
        $this->delivery()->send($a, new SendInput(['x@example.com']));

        $count = fn (InvoiceFilter $f): int => $this->reader()->list(new InvoiceListQuery($f))->total;
        self::assertSame(3, $count(new InvoiceFilter()));
        self::assertSame(3, $count(new InvoiceFilter(types: [DocumentType::Invoice])));
        self::assertSame(2, $count(new InvoiceFilter(lifecycles: [Lifecycle::Issued])));
        self::assertSame(1, $count(new InvoiceFilter(deliveries: [DeliveryStatus::Sent])));
        self::assertSame(3, $count(new InvoiceFilter(payments: [PaymentStatus::Unpaid])));
        self::assertSame(1, $count(new InvoiceFilter(overdue: true)));
        self::assertSame(2, $count(new InvoiceFilter(overdue: false)));
        self::assertSame(1, $count(new InvoiceFilter(customer: new CustomerRef('crm.company', '1'))));
        self::assertSame(1, $count(new InvoiceFilter(source: $ref)));
        self::assertSame(3, $count(new InvoiceFilter(seriesKeys: ['default'])));
        self::assertSame(2, $count(new InvoiceFilter(from: new DateImmutable('2026-11-01'), to: new DateImmutable('2026-11-30'))));
        self::assertSame(1, $count(new InvoiceFilter(currency: 'USD')));
        self::assertSame(1, $count(new InvoiceFilter(text: 'F2026-00002')));
        // Case-insensitive on every engine (number and customer name).
        self::assertSame(1, $count(new InvoiceFilter(text: 'f2026-00002')));
        self::assertGreaterThanOrEqual(1, $count(new InvoiceFilter(text: 'bUYER')));
        self::assertSame(3, $count(new InvoiceFilter(text: '')));
        foreach (InvoiceListQuery::SORTS as $sort) {
            self::assertCount(3, $this->reader()->list(new InvoiceListQuery(new InvoiceFilter(), $sort, 'asc'))->items);
        }
        $views = $this->reader()->list(new InvoiceListQuery(perPage: 10))->items;
        self::assertTrue(array_reduce($views, static fn (bool $carry, $v): bool => $carry || $v->overdue, false));

        $ledger = $this->reader()->sourceLedger($ref);
        self::assertSame(0, $ledger->issuedTotalMinor);
        self::assertSame(121, $ledger->draftTotalMinor);
        $this->issue($b);
        self::assertSame(121, $this->reader()->sourceLedger($ref)->issuedTotalMinor);

        $this->draft(new DraftInput(customerRef: new CustomerRef('crm.company', '1'), lines: [new DraftLineInput('D', 10_000, 100, 210_000)]));
        $counts = $this->reader()->counts(new CustomerRef('crm.company', '1'));
        self::assertSame(2, $counts->count);
        self::assertSame(1, $counts->byLifecycle['draft'] ?? null);
        self::assertSame(1, $counts->byLifecycle['issued'] ?? null);
        self::assertSame([], $this->inner(InvoiceStoreInterface::class)->linesOf(new TenantRef('default'), []));
        self::assertSame(['EUR' => ['total' => 121, 'outstanding' => 121]], $counts->amounts);
        $this->st()->grants['amounts_view'] = false;
        self::assertNull($this->reader()->counts(new CustomerRef('crm.company', '1'))->amounts);
    }

    public function testLedgerIgnoresOtherCurrenciesAndUnknownSources(): void
    {
        $this->kit();
        $ref                                   = new SourceRef('test.quote', 'q');
        $this->st()->sources[$ref->toString()] = new SourceDocument($ref, Currency::of('EUR'), 'Q', [new SourceLine('L', 10_000, 100, 210_000)], 121);
        $this->drafts()->createFromSource($ref, new DraftInput(customer: self::customer(), currency: 'GBP'));
        self::assertSame(0, $this->reader()->sourceLedger($ref)->draftTotalMinor);
        $this->drafts()->createFromSource($ref, new DraftInput(customer: self::customer()));
        self::assertSame(121, $this->reader()->sourceLedger($ref)->draftTotalMinor);
        $this->expectException(NotAvailableException::class);
        $this->reader()->sourceLedger(new SourceRef('other', 'x'));
    }

    public function testNextNumberPreviewOfASeriesTokenFormat(): void
    {
        $this->kit();
        $this->st()->series = [new InvoiceSeries(DocumentType::Invoice, 'pro', 'Professional', '{SERIES}-{YYYY}-{NUM:4}')];
        $this->issuer();
        $first = $this->issue($this->draft(new DraftInput(customer: self::customer(), seriesKey: 'pro', lines: [new DraftLineInput('A', 10_000, 100, 210_000)])));
        self::assertMatchesRegularExpression('/\APRO-\d{4}-0001\z/', $first->number);
        $next = substr($first->number, 0, -4) . '0002';
        // The preview peeks the same counter the issue draws (the series key is part of the scope and of the number).
        self::assertSame($next, $this->reader()->series()[0]->nextNumber);
        self::assertSame($next, $this->drafts()->previewNumber(DocumentType::Invoice, 'pro'));
        self::assertSame($next, $this->issue($this->draft(new DraftInput(customer: self::customer(), seriesKey: 'pro', lines: [new DraftLineInput('A', 10_000, 100, 210_000)])))->number);
    }

    public function testTotalsBySeriesAndSeriesInUse(): void
    {
        $this->kit();
        $this->st()->series = [new InvoiceSeries(DocumentType::Invoice, 'shop', 'Shop', 'S{NUM}'), new InvoiceSeries(DocumentType::Invoice, 'web', 'Web', 'W{NUM}')];
        $this->issuer();
        $this->st()->rates['USD'] = new ExchangeRate(Currency::of('USD'), 1_100_000, new DateImmutable('2026-11-29'));
        $this->issue($this->draft(new DraftInput(customer: self::customer(), seriesKey: 'shop', lines: [new DraftLineInput('A', 10_000, 100, 210_000)])));
        $this->issue($this->draft(new DraftInput(customer: self::customer(), seriesKey: 'shop', currency: 'USD', lines: [new DraftLineInput('A', 10_000, 200, 210_000)])));
        $this->issue($this->draft(new DraftInput(customer: self::customer(), seriesKey: 'web', lines: [new DraftLineInput('A', 10_000, 300, 210_000)])));
        $this->draft(new DraftInput(customer: self::customer(), seriesKey: 'web', lines: [new DraftLineInput('A', 10_000, 999, 210_000)]));
        // The web series is archived: its label falls back to the latest snapshot.
        $this->st()->series = [new InvoiceSeries(DocumentType::Invoice, 'shop', 'Shop renamed', 'S{NUM}')];

        $totals = $this->totals()->totals();
        self::assertCount(2, $totals);
        self::assertSame('shop', $totals[0]->seriesKey);
        self::assertSame('Shop renamed', $totals[0]->seriesLabel);
        self::assertSame(2, $totals[0]->count);
        self::assertSame(['EUR', 'USD'], array_map(static fn (SeriesCurrencyTotals $c): string => $c->currency, $totals[0]->perCurrency));
        self::assertSame('Web', $totals[1]->seriesLabel);
        self::assertSame(363, $totals[1]->perCurrency[0]->totalMinor);
        self::assertCount(1, $this->totals()->totals(new InvoiceFilter(types: [DocumentType::Invoice], seriesKeys: ['web'])));
        self::assertSame(2, $this->totals()->totals(new InvoiceFilter(lifecycles: [Lifecycle::Draft, Lifecycle::Issued], seriesKeys: ['web']))[0]->count);

        $use = $this->reader()->seriesInUse();
        self::assertSame(['shop', 'web'], array_map(static fn (SeriesUsage $u): string => $u->seriesKey, $use));
        self::assertTrue($use[0]->active);
        self::assertFalse($use[1]->active);
        self::assertSame(2, $use[1]->count);

        $options = $this->reader()->series();
        self::assertSame('S3', $options[0]->nextNumber);
    }

    public function testSeriesInUseMergesRenamedLabels(): void
    {
        $this->kit();
        $this->st()->series = [new InvoiceSeries(DocumentType::Invoice, 'main', 'A label', 'M{NUM}')];
        $this->issuer();
        $this->issue($this->draft());
        $this->clock()->modify('+1 day');
        $this->st()->series = [new InvoiceSeries(DocumentType::Invoice, 'main', 'B label', 'M{NUM}')];
        $this->issue($this->draft());
        $this->st()->series = [];
        $use                = $this->reader()->seriesInUse();
        self::assertSame('B label', $use[0]->seriesLabel);
        self::assertSame(2, $use[0]->count);
    }

    public function testPdfStatesAndRateLimit(): void
    {
        $this->kit(['rate_limits' => ['pdf' => ['limit' => 3, 'interval' => '1 hour']]]);
        $this->issuer();
        $draft = $this->draft();
        try {
            $this->reader()->pdf($draft);
            self::fail('INV_002 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        $this->st()->failRender = true;
        $this->issue($draft);
        try {
            $this->reader()->pdf($draft);
            self::fail('INV_011 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::PDF_NOT_READY, $e->conflictCode);
        }
        $this->st()->failRender = false;
        $this->documents()->retry(null, 1);
        $this->reader()->pdf($draft);
        $this->expectException(RateLimitedException::class);
        $this->reader()->pdf($draft);
    }

    public function testNotFound(): void
    {
        $this->kit();
        try {
            $this->reader()->get('not-a-uuid');
            self::fail('404 expected.');
        } catch (NotAvailableException) {
        }
        $this->expectException(NotAvailableException::class);
        $this->reader()->get('00000000-0000-7000-8000-000000000000');
    }
}
