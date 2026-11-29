<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Model;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxIdKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Tax\InvoiceTotals;
use Nowo\InvoiceKitBundle\Domain\Tax\InvoiceTotalsCalculator;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SC-002: every fiscal mutator refuses an issued invoice; the issued-only mutators refuse a draft.
 */
final class InvoiceTest extends TestCase
{
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-29 10:00:00', new DateTimeZone('UTC'));
    }

    private function draft(): Invoice
    {
        return new Invoice('0193a0b4-1111-7aaa-8bbb-123456789abc', 'default', 'invoice', 'default', 'F', 'USD', 2, 'en', 'alice', self::now(), new SourceRef('crm.quote', 'q1'));
    }

    private function customer(): CustomerSnapshot
    {
        return new CustomerSnapshot('Buyer', new PostalAddress('ES', 'L1', 'L2', '28001', 'Madrid', 'M'), new TaxId('B58818501', 'ES', TaxIdKind::EsCif), 'b@x.co', CustomerKind::Consumer, true, true, 'es');
    }

    private static function totals(): InvoiceTotals
    {
        return InvoiceTotalsCalculator::withEur(InvoiceTotalsCalculator::compute([new LineInput(10_000, 10_000, 210_000)]), 2, 2_000_000);
    }

    private function issued(): Invoice
    {
        $invoice = $this->draft();
        $invoice->issue(new InvoiceNumber('F2026-1', 'default', 'F2026-#', 1), new InvoiceSeries(DocumentType::Invoice, 'other', 'Other label', 'F{YYYY}-{NUM}'), new DateImmutable('2026-11-29'), 'bob', ['legal_name' => 'S'], 'sealed', "M1\nM2", TaxScenario::Domestic, self::totals(), self::now());

        return $invoice;
    }

    public function testDraftLifecycleAndGetters(): void
    {
        $invoice = $this->draft();
        self::assertSame(Lifecycle::Draft, $invoice->getLifecycle());
        self::assertTrue($invoice->allows(InvoiceAction::Edit));
        self::assertFalse($invoice->allows(InvoiceAction::Pdf));
        self::assertNull($invoice->getCustomer());
        self::assertSame('crm.quote:q1', $invoice->getSource()?->toString());
        $invoice->changeSeries('s2', 'Label 2', self::now());
        $invoice->changeCustomer(new CustomerRef('crm.company', 'c1'), $this->customer(), self::now());
        $invoice->changeHeader('USD', 2, 'es', new DateImmutable('2026-11-01'), new DateImmutable('2026-12-29'), 'Terms', 'Notes', self::now());
        $invoice->changeRate(new ExchangeRate(Currency::of('USD'), 2_000_000, new DateImmutable('2026-11-28'), 'ecb'), self::now());
        $invoice->retotal(TaxScenario::Export, self::totals(), self::now());
        $invoice->changeInternalNotes('internal', self::now());
        self::assertSame(7, $invoice->getVersion());
        self::assertSame('s2', $invoice->getSeriesKey());
        self::assertSame('Label 2', $invoice->getSeriesLabel());
        self::assertSame('crm.company:c1', $invoice->getCustomerRef()?->toString());
        $customer = $invoice->getCustomer();
        self::assertNotNull($customer);
        self::assertSame(CustomerKind::Consumer, $customer->kind);
        self::assertSame(TaxIdKind::EsCif, $customer->taxId?->kind);
        self::assertSame('Buyer', $invoice->getCustomerName());
        self::assertSame('b@x.co', $invoice->getCustomerEmailKey());
        self::assertSame('B58818501', $invoice->getCustomerTaxIdKey());
        self::assertSame('2026-11-01', $invoice->getOperationDate()?->value);
        self::assertSame('2026-12-29', $invoice->getDueDate()?->value);
        self::assertSame('Terms', $invoice->getPaymentTerms());
        self::assertSame('Notes', $invoice->getCustomerNotes());
        self::assertSame('internal', $invoice->getInternalNotes());
        self::assertSame('ecb', $invoice->getRate()?->source);
        self::assertSame(TaxScenario::Export, $invoice->getTaxScenario());
        self::assertSame(12100, $invoice->getTotalMinor());
        self::assertSame(10000, $invoice->getNetMinor());
        self::assertSame(2100, $invoice->getTaxMinor());
        self::assertSame(0, $invoice->getSurchargeMinor());
        self::assertNull($invoice->getWithholdingRateE4());
        self::assertSame(0, $invoice->getWithholdingMinor());
        self::assertSame(1050, $invoice->getTaxEurMinor());
        self::assertSame(6050, $invoice->getTotalEurMinor());
        self::assertSame(5000, $invoice->getNetEurMinor());
        self::assertSame(0, $invoice->getSurchargeEurMinor());
        self::assertSame('es', $invoice->getLocale());
        self::assertSame('USD', $invoice->getCurrency());
        self::assertSame(2, $invoice->getCurrencyExponent());
        self::assertSame(DocumentType::Invoice, $invoice->getDocumentType());
        self::assertSame('default', $invoice->getTenantId());
        self::assertSame('alice', $invoice->getCreatedBy());
        self::assertEquals(self::now(), $invoice->getCreatedAt());
        self::assertEquals(self::now(), $invoice->getUpdatedAt());
        self::assertNull($invoice->getNumber());
        self::assertNull($invoice->getPeriodKey());
        self::assertNull($invoice->getSequenceValue());
        self::assertNull($invoice->getIssueDate());
        self::assertNull($invoice->getIssuedAt());
        self::assertNull($invoice->getIssuedBy());
        self::assertNull($invoice->getIssuerSnapshot());
        self::assertNull($invoice->getIssuerIbanSealed());
        self::assertNull($invoice->getLegalMentions());
        self::assertNull($invoice->getRedactedAt());
        self::assertNull($invoice->getDocumentHash());
        self::assertNull($invoice->getLastSentAt());
        self::assertSame(PdfStatus::None, $invoice->getPdfStatus());
        self::assertSame(VerifactuStatus::Off, $invoice->getVerifactuStatus());
        self::assertSame(0, $invoice->getRectifiedTotalMinor());
        self::assertSame(0, $invoice->getPaidMinor());
        $invoice->changeCustomer(null, null, self::now());
        self::assertNull($invoice->getCustomer());
        self::assertNull($invoice->getCustomerRef());
        $invoice->changeRate(null, self::now());
        self::assertNull($invoice->getRate());
        $invoice->assertDraft();
    }

    public function testIssueFreezes(): void
    {
        $invoice = $this->issued();
        self::assertSame(Lifecycle::Issued, $invoice->getLifecycle());
        self::assertSame('F2026-1', $invoice->getNumber());
        self::assertSame('other', $invoice->getSeriesKey());
        self::assertSame('Other label', $invoice->getSeriesLabel());
        self::assertSame('F2026-#', $invoice->getPeriodKey());
        self::assertSame(1, $invoice->getSequenceValue());
        self::assertSame('2026-11-29', $invoice->getIssueDate()?->value);
        self::assertSame('bob', $invoice->getIssuedBy());
        self::assertSame(['legal_name' => 'S'], $invoice->getIssuerSnapshot());
        self::assertSame('sealed', $invoice->getIssuerIbanSealed());
        self::assertSame("M1\nM2", $invoice->getLegalMentions());
        self::assertSame(PdfStatus::Pending, $invoice->getPdfStatus());
        self::assertSame(PaymentStatus::Unpaid, $invoice->getPaymentStatus());
        self::assertSame(12100, $invoice->getOutstandingMinor());
        self::assertNotNull($invoice->getIssuedAt());
        self::assertTrue($invoice->allows(InvoiceAction::Send));

        $invoice->recordDelivery(self::now());
        self::assertSame(DeliveryStatus::Sent, $invoice->getDeliveryStatus());
        self::assertSame(1, $invoice->getSendCount());
        self::assertNotNull($invoice->getLastSentAt());
        $invoice->markVerifactu(VerifactuStatus::Chained, self::now());
        self::assertSame(VerifactuStatus::Chained, $invoice->getVerifactuStatus());
        $invoice->changeInternalNotes(null, self::now());
        $invoice->forgetCustomerRef(self::now());
        self::assertNull($invoice->getCustomerRef());
    }

    public function testDocumentStatusRules(): void
    {
        $invoice = $this->issued();
        $invoice->markDocumentFailed(self::now());
        self::assertSame(PdfStatus::Failed, $invoice->getPdfStatus());
        $invoice->markDocumentStored('h1', self::now());
        self::assertSame(PdfStatus::Stored, $invoice->getPdfStatus());
        self::assertSame('h1', $invoice->getDocumentHash());
        $version = $invoice->getVersion();
        $invoice->markDocumentStored('h1', self::now());
        self::assertSame($version, $invoice->getVersion());
        $invoice->markDocumentRemoved(self::now());
        self::assertSame(PdfStatus::Removed, $invoice->getPdfStatus());
        self::assertSame('h1', $invoice->getDocumentHash());
    }

    public function testRedactCustomerOnce(): void
    {
        $invoice = $this->issued();
        $invoice->redactCustomer('[redacted]', self::now());
        self::assertSame('[redacted]', $invoice->getCustomerName());
        self::assertNull($invoice->getCustomerTaxIdKey());
        self::assertNotNull($invoice->getRedactedAt());
        $this->expectException(InvoiceLockedException::class);
        $invoice->redactCustomer('[redacted]', self::now());
    }

    /**
     * @return iterable<string, array{Closure(Invoice): void}>
     */
    public static function fiscalMutators(): iterable
    {
        yield 'changeSeries' => [static fn (Invoice $i) => $i->changeSeries('k', 'L', self::now())];
        yield 'changeCustomer' => [static fn (Invoice $i) => $i->changeCustomer(null, null, self::now())];
        yield 'changeHeader' => [static fn (Invoice $i) => $i->changeHeader('EUR', 2, 'en', null, null, null, null, self::now())];
        yield 'changeRate' => [static fn (Invoice $i) => $i->changeRate(null, self::now())];
        yield 'retotal' => [static fn (Invoice $i) => $i->retotal(TaxScenario::Domestic, self::totals(), self::now())];
        yield 'issue' => [static fn (Invoice $i) => $i->issue(new InvoiceNumber('F2', 'default', 'F#', 2), new InvoiceSeries(DocumentType::Invoice, 'default', 'L', 'F{NUM}'), new DateImmutable('2026-11-29'), 'bob', [], null, null, TaxScenario::Domestic, self::totals(), self::now())];
        yield 'assertDraft' => [static fn (Invoice $i) => $i->assertDraft()];
        yield 'markDocumentFailed when not pending' => [static function (Invoice $i): void {
            $i->markDocumentStored('h', self::now());
            $i->markDocumentFailed(self::now());
        }];
        yield 'markDocumentStored other hash' => [static function (Invoice $i): void {
            $i->markDocumentStored('h', self::now());
            $i->markDocumentStored('other', self::now());
        }];
        yield 'markDocumentStored when removed' => [static function (Invoice $i): void {
            $i->markDocumentStored('h', self::now());
            $i->markDocumentRemoved(self::now());
            $i->markDocumentStored('h2', self::now());
        }];
        yield 'markDocumentRemoved when pending' => [static fn (Invoice $i) => $i->markDocumentRemoved(self::now())];
    }

    #[DataProvider('fiscalMutators')]
    public function testIssuedInvoiceRefusesFiscalChanges(Closure $mutate): void
    {
        $this->expectException(InvoiceLockedException::class);
        $mutate($this->issued());
    }

    /**
     * @return iterable<string, array{Closure(Invoice): void}>
     */
    public static function issuedOnlyMutators(): iterable
    {
        yield 'markDocumentStored' => [static fn (Invoice $i) => $i->markDocumentStored('h', self::now())];
        yield 'markDocumentFailed' => [static fn (Invoice $i) => $i->markDocumentFailed(self::now())];
        yield 'recordDelivery' => [static fn (Invoice $i) => $i->recordDelivery(self::now())];
        yield 'markVerifactu' => [static fn (Invoice $i) => $i->markVerifactu(VerifactuStatus::Chained, self::now())];
        yield 'redactCustomer' => [static fn (Invoice $i) => $i->redactCustomer('x', self::now())];
    }

    #[DataProvider('issuedOnlyMutators')]
    public function testDraftRefusesIssuedOnlyChanges(Closure $mutate): void
    {
        $this->expectException(InvoiceLockedException::class);
        $mutate($this->draft());
    }
}
