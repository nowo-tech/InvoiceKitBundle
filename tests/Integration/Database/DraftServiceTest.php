<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceLine;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;

/**
 * Drafts (FR-005 / FR-006): create, update, delete, previews, internal notes, input checks.
 */
final class DraftServiceTest extends InvoiceTestCase
{
    public function testUpdateEveryField(): void
    {
        $this->kit();
        $this->st()->series = [new InvoiceSeries(DocumentType::Invoice, 'main', 'Main', 'M{NUM}'), new InvoiceSeries(DocumentType::Invoice, 'other', 'Other', 'O{NUM}')];
        $this->issuer();
        $id     = $this->draft(new DraftInput(customer: self::customer(), internalNotes: 'secret', lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $detail = $this->reader()->get($id);
        self::assertSame('secret', $detail->internalNotes);
        self::assertSame('Notes', $detail->customerNotes);
        self::assertSame('2026-12-14', $detail->invoice->dueDate?->value);

        $version = $this->drafts()->update($id, new DraftInput(
            customer: self::customer('FR', '75001'),
            seriesKey: 'other',
            currency: 'EUR',
            locale: 'fr',
            operationDate: new DateImmutable('2026-11-20'),
            dueDate: new DateImmutable('2026-12-31'),
            paymentTerms: '30 days',
            customerNotes: 'Thanks',
            internalNotes: '',
            lines: [new DraftLineInput('B', 20_000, 100, 210_000), new DraftLineInput('C', 10_000, 50, 0, TaxCategory::Exempt, exemptionCode: ExemptionCode::E1, exemptionReason: 'Art. 20')],
        ), $detail->invoice->version);
        $detail = $this->reader()->get($id);
        self::assertSame($version, $detail->invoice->version);
        self::assertSame('other', $detail->invoice->seriesKey);
        self::assertSame('Other', $detail->invoice->seriesLabel);
        self::assertSame('fr', $detail->locale);
        self::assertNull($detail->internalNotes);
        self::assertSame(250, $detail->invoice->netMinor);
        self::assertCount(2, $detail->lines);
        self::assertSame('2026-11-20', $detail->operationDate?->value);

        // Keep lines, clear operation date; same series key is no change.
        $version = $this->drafts()->update($id, new DraftInput(seriesKey: 'other', clearOperationDate: true), $version);
        self::assertNull($this->reader()->get($id)->operationDate);
        self::assertCount(2, $this->reader()->get($id)->lines);

        // Currency change takes the port's rate; clear it again.
        $this->st()->rates['USD'] = new ExchangeRate(Currency::of('USD'), 1_100_000, new DateImmutable('2026-11-29'));
        $version                  = $this->drafts()->update($id, new DraftInput(currency: 'USD'), $version);
        self::assertSame('ecb', $this->reader()->get($id)->rate?->source);
        // clearRate falls back to the port's rate (reported): clear it with no port rate.
        unset($this->st()->rates['USD']);
        $version = $this->drafts()->update($id, new DraftInput(clearRate: true), $version);
        self::assertNull($this->reader()->get($id)->rate);
        $version = $this->drafts()->update($id, new DraftInput(currency: 'EUR'), $version);
        self::assertNull($this->reader()->get($id)->rate);

        // A typed rate of another currency is dropped.
        $version = $this->drafts()->update($id, new DraftInput(rate: new ExchangeRate(Currency::of('GBP'), 900_000, new DateImmutable('2026-11-29'))), $version);
        self::assertNull($this->reader()->get($id)->rate);

        // Customer from the host.
        $this->st()->customers['crm.contact:7'] = self::customer();
        $version                                = $this->drafts()->update($id, new DraftInput(customerRef: new CustomerRef('crm.contact', '7')), $version);
        self::assertSame('crm.contact', $this->reader()->get($id)->customerRef?->type);

        try {
            $this->drafts()->update($id, new DraftInput(seriesKey: 'nope'), $version);
            self::fail('INV_004 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::SERIES, $e->inputCode);
        }
        try {
            $this->drafts()->update($id, new DraftInput(), $version - 1);
            self::fail('INV_001 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STALE, $e->conflictCode);
        }
        $this->drafts()->delete($id, $version);
        $this->expectException(NotAvailableException::class);
        $this->reader()->get($id);
    }

    public function testInputChecks(): void
    {
        $this->kit();
        try {
            $this->drafts()->createBlank(new DraftInput(currency: 'XXX', locale: 'xx', paymentTerms: "\x01", rate: new ExchangeRate(Currency::of('USD'), 1, new DateImmutable('2026-01-01'))));
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['currency' => 'error.currency', 'locale' => 'error.locale', 'payment_terms' => 'error.text', 'rate' => 'error.rate_currency'], $e->errors);
        }
        try {
            $this->drafts()->createBlank(new DraftInput(type: DocumentType::Rectifying));
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['type' => 'error.document_type'], $e->errors);
        }
        try {
            $this->drafts()->createBlank(new DraftInput(customerRef: new CustomerRef('crm.company', 'gone')));
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['customer' => 'error.customer_unknown'], $e->errors);
        }
        try {
            $this->drafts()->createFromSource(new SourceRef('test.quote', 'missing'));
            self::fail('404 expected.');
        } catch (NotAvailableException) {
        }
        try {
            $this->drafts()->createFromSource(new SourceRef('other.type', 'x'));
            self::fail('404 expected.');
        } catch (NotAvailableException) {
        }
        try {
            $this->drafts()->changeInternalNotes($this->draft(), "\x01", 1);
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['internal_notes' => 'error.text'], $e->errors);
        }
    }

    public function testCurrencyOfAnotherExponentNeedsTheLines(): void
    {
        $this->kit();
        $id = $this->draft();
        try {
            // EUR 100.00 = 10000 minor units would silently become JPY 10000.
            $this->drafts()->update($id, new DraftInput(currency: 'JPY', rate: new ExchangeRate(Currency::of('JPY'), 160_000_000, new DateImmutable('2026-11-27'))), $this->version($id));
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['currency' => 'error.currency_lines'], $e->errors);
        }
        self::assertSame(10_000, $this->reader()->get($id)->invoice->netMinor);
        // The same exponent keeps the lines; another one with the lines sent again is fine.
        $this->drafts()->update($id, new DraftInput(currency: 'USD', rate: new ExchangeRate(Currency::of('USD'), 1_100_000, new DateImmutable('2026-11-27'))), $this->version($id));
        $this->drafts()->update($id, new DraftInput(currency: 'JPY', rate: new ExchangeRate(Currency::of('JPY'), 160_000_000, new DateImmutable('2026-11-27')), lines: [new DraftLineInput('Consulting', 10_000, 100, 210_000)]), $this->version($id));
        self::assertSame('JPY', $this->reader()->get($id)->invoice->currency);
        self::assertSame(100, $this->reader()->get($id)->invoice->netMinor);
        // A draft without lines may change freely.
        $empty = $this->draft(lines: []);
        $this->drafts()->update($empty, new DraftInput(currency: 'JPY', rate: new ExchangeRate(Currency::of('JPY'), 160_000_000, new DateImmutable('2026-11-27'))), $this->version($empty));
        self::assertSame('JPY', $this->reader()->get($empty)->invoice->currency);
    }

    public function testFromSourceCopiesLinesAndCustomer(): void
    {
        $this->kit();
        $ref                                    = new SourceRef('test.quote', 'q1');
        $this->st()->customers['crm.company:1'] = self::customer();
        $this->st()->sources[$ref->toString()]  = new SourceDocument($ref, Currency::of('EUR'), 'Quote', [new SourceLine('Line', 10_000, 1_000, 210_000), new SourceLine('Ex', 10_000, 1_000, 0, TaxCategory::Exempt, exemptionCode: ExemptionCode::E2)], 2_210, new CustomerRef('crm.company', '1'));
        $id                                     = $this->drafts()->createFromSource($ref);
        $detail                                 = $this->reader()->get($id);
        self::assertSame('test.quote', $detail->source?->type);
        self::assertSame('crm.company', $detail->customerRef?->type);
        self::assertSame(2_210, $detail->invoice->totalMinor);
        self::assertSame('E2', $detail->lines[1]->exemptionReason);
    }

    public function testPreviewsAndNotes(): void
    {
        $this->kit(['rate_limits' => ['preview' => ['limit' => 2, 'interval' => '1 hour']]]);
        self::assertSame('F2026-00001', $this->drafts()->previewNumber(DocumentType::Invoice, null));
        self::assertNull($this->drafts()->previewNumber(DocumentType::Invoice, 'nope'));
        $id  = $this->draft();
        $pdf = $this->drafts()->previewPdf($id);
        self::assertStringStartsWith('%PDF-1.4 draft', $pdf->bytes);
        $this->st()->failRender = true;
        try {
            $this->drafts()->previewPdf($id);
            self::fail('404 expected.');
        } catch (NotAvailableException) {
        }
        $this->st()->failRender = false;
        try {
            $this->drafts()->previewPdf($id);
            self::fail('Rate limit expected.');
        } catch (RateLimitedException) {
        }

        $version = $this->drafts()->changeInternalNotes($id, 'note', $this->version($id));
        self::assertSame('note', $this->reader()->get($id)->internalNotes);
        $this->drafts()->changeInternalNotes($id, '', $version);
        self::assertNull($this->reader()->get($id)->internalNotes);
        try {
            $this->drafts()->changeInternalNotes($id, 'x', 1);
            self::fail('INV_001 expected.');
        } catch (ConflictException) {
        }
    }

    public function testPreviewOfIssuedAndWithoutRenderer(): void
    {
        $this->kit();
        $this->issuer();
        $id = $this->draft();
        $this->issue($id);
        try {
            $this->drafts()->previewPdf($id);
            self::fail('INV_002 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }

        $this->kit(['documents' => ['renderer' => null]]);
        $this->expectException(NotAvailableException::class);
        $this->drafts()->previewPdf($this->draft());
    }

    public function testExchangeRatePortFailureIsNoRate(): void
    {
        $this->kit();
        $this->st()->rates['USD'] = new ExchangeRate(Currency::of('USD'), 1_000_000, new DateImmutable('2026-11-29'));
        $this->st()->failRates    = true;
        $id                       = $this->draft(new DraftInput(customer: self::customer(), currency: 'USD', lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        self::assertNull($this->reader()->get($id)->rate);
    }
}
