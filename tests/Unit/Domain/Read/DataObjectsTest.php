<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Read;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceDocumentStored;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceDraftCreated;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceDraftDeleted;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceIssued;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceSent;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Read\DeliveryOutcome;
use Nowo\InvoiceKitBundle\Domain\Read\DeliveryView;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDetail;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocumentGroup;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocumentLine;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceLineView;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListResult;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceSeriesTotals;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceSettingsView;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceView;
use Nowo\InvoiceKitBundle\Domain\Read\IssuedInvoiceRecord;
use Nowo\InvoiceKitBundle\Domain\Read\IssueOutcome;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesCurrencyTotals;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesOption;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesUsage;
use Nowo\InvoiceKitBundle\Domain\Read\StoredPdf;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DataObjectsTest extends TestCase
{
    public function testReadModels(): void
    {
        $now      = new DateTimeImmutable();
        $view     = new InvoiceView('i', DocumentType::Invoice, Lifecycle::Draft, 'default', 'L', null, null, null, null, 'EUR', 2, 0, 0, 0, DeliveryStatus::NotSent, PaymentStatus::Unpaid, PdfStatus::None, 0, false, 1, $now);
        $line     = new InvoiceLineView('l', 0, 'D', 10_000, 100, null, null, 100, TaxCategory::Standard, 210_000, null, null, SupplyKind::Services, null, null, null);
        $detail   = new InvoiceDetail($view, [$line], [], null, null, null, null, TaxScenario::Domestic, null, null, 0, null, 0, null, null, null, null, null, [], [new DeliveryView('send', $now, ['a@b.co'], 'a')], null, VerifactuStatus::Off, 'en', 'a', null);
        $customer = new CustomerSnapshot('B', new PostalAddress('ES'));
        self::assertSame('i', $detail->invoice->id);
        self::assertSame(1, (new InvoiceListResult([$view], 1, 1, 25))->total);
        self::assertSame('E1', (new InvoiceDocumentGroup('exempt', '0', 'E1', '1', '0', '0'))->exemptionCode);
        self::assertSame('D', (new InvoiceDocumentLine('D', null, '1', '1', null, '1', '21', 'standard', null))->description);
        self::assertSame('EUR', (new InvoiceSeriesTotals('a', 'A', 1, [new SeriesCurrencyTotals('EUR', 1, 1, 0, 0, 0, 1)]))->perCurrency[0]->currency);
        self::assertSame(6, (new InvoiceSettingsView(6, null, null, 0, null, null, 0, true, []))->retentionYears);
        self::assertSame('F1', (new IssueOutcome('i', 'F1', 2, PdfStatus::Stored))->number);
        self::assertSame(1, (new DeliveryOutcome('i', 'F1', 1, null))->recipientCount);
        self::assertTrue((new SeriesOption(new InvoiceSeries(DocumentType::Invoice, 'default', 'L', 'F{NUM}'), true, 'F1'))->default);
        self::assertTrue((new SeriesUsage('a', 'A', 2, true))->active);
        self::assertSame('F1.pdf', (new StoredPdf('i', 'F1', '%PDF-', 'h', 'F1.pdf'))->fileName);
        self::assertSame('F1', (new IssuedInvoiceRecord(TenantRef::default(), 'i', DocumentType::Invoice, 'F1', 'default', new DateImmutable('2026-01-01'), null, [], $customer, TaxScenario::Domestic, [], 'EUR', 0, 0, 0, null))->number);
        self::assertSame('i', (new Invoice('i', 't', 'invoice', 'default', 'L', 'EUR', 2, 'en', 'a', $now))->getId());
    }

    public function testEventsAndExceptions(): void
    {
        $now = new DateTimeImmutable();
        $t   = TenantRef::default();
        self::assertSame('h', (new InvoiceDocumentStored($t, null, $now, 'i', 'h'))->hash);
        self::assertNull((new InvoiceDraftCreated($t, null, $now, 'i'))->source);
        self::assertSame('i', (new InvoiceDraftDeleted($t, null, $now, 'i'))->invoiceId);
        self::assertSame('F1', (new InvoiceIssued($t, null, $now, 'i', 'F1', DocumentType::Invoice, null, null))->number);
        self::assertSame(2, (new InvoiceSent($t, null, $now, 'i', 2))->recipientCount);

        self::assertSame(InvoicePermission::View, (new AccessDeniedException(InvoicePermission::View))->permission);
        $conflict = new ConflictException(ConflictException::PDF_NOT_READY, 2, new RuntimeException(), ['reason' => 'x']);
        self::assertSame(['INV_011', 2, ['reason' => 'x']], [$conflict->conflictCode, $conflict->retryAfter, $conflict->details]);
        self::assertNotSame('', (new DocumentTamperedException())->getMessage());
        $input = InvalidInputException::field('series', 'error.series_unknown', InvalidInputException::SERIES);
        self::assertSame(['series' => 'error.series_unknown'], $input->errors);
        self::assertSame('INV_004', $input->inputCode);
        self::assertSame(['rate'], (new IssuerIncompleteException(['rate']))->missing);
        self::assertNotNull((new NotAvailableException(new RuntimeException()))->getPrevious());
        self::assertSame('INV_009', (new UnavailableException())->unavailableCode);
    }

    public function testSeriesRules(): void
    {
        self::assertSame(ExemptionCode::E1, ExemptionCode::from('E1'));
        foreach (['Bad key', 'F{YYYY}'] as $n => $bad) {
            try {
                new InvoiceSeries(DocumentType::Invoice, $n === 0 ? $bad : 'ok', 'L', $n === 0 ? 'F{NUM}' : $bad);
                self::fail('Expected a refusal.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
