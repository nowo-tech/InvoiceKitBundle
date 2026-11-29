<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Nowo\InvoiceKitBundle\Application\DeliveryServiceInterface;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The block A path end to end: issuer, draft, issue (number, snapshot, totals, stored PDF), send, list, read.
 */
final class IssueFlowTest extends KernelTestCase
{
    public function testDraftIssueAndSend(): void
    {
        $c     = $this->boot();
        $draft = $this->draft($c);
        $this->issuer($c);

        $outcome = $this->service($c, InvoiceIssuerServiceInterface::class)->issue($draft, 1 + 0 + $this->version($c, $draft) - 1);
        self::assertSame('F2026-00001', $outcome->number);
        self::assertSame(PdfStatus::Stored, $outcome->pdf);

        $detail = $this->service($c, InvoiceReaderInterface::class)->get($draft);
        self::assertSame(Lifecycle::Issued, $detail->invoice->lifecycle);
        self::assertSame(12100, $detail->invoice->totalMinor);
        self::assertSame('2026-11-29', $detail->invoice->issueDate?->value);
        self::assertSame('ES** **** **** **** **05 1332', $detail->issuer['iban_masked'] ?? null);

        $pdf = $this->service($c, InvoiceReaderInterface::class)->pdf($draft);
        self::assertStringStartsWith('%PDF-', $pdf->bytes);
        self::assertSame('F2026-00001.pdf', $pdf->fileName);

        $sent = $this->service($c, DeliveryServiceInterface::class)->send($draft, new SendInput(['buyer@example.com']));
        self::assertSame(1, $sent->recipientCount);
        self::assertCount(1, $this->state($c)->mails);

        $list = $this->service($c, InvoiceReaderInterface::class)->list(new InvoiceListQuery());
        self::assertSame(1, $list->total);

        $second = $this->draft($c);
        self::assertSame('F2026-00002', $this->service($c, InvoiceIssuerServiceInterface::class)->issue($second, $this->version($c, $second))->number);
    }

    private function draft(ContainerInterface $c): string
    {
        return $this->service($c, InvoiceDraftServiceInterface::class)->createBlank(new DraftInput(
            customer: new CustomerSnapshot('Buyer SL', new PostalAddress('ES', 'Calle 1', null, '28001', 'Madrid'), new TaxId('B12345674', 'ES'), 'buyer@example.com'),
            lines: [new DraftLineInput('Consulting', 10_000, 10_000, 210_000)],
        ));
    }

    private function issuer(ContainerInterface $c): void
    {
        $this->service($c, InvoiceSettingsServiceInterface::class)->updateIssuer(new IssuerInput(new IssuerProfile('Seller SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 1', null, '28013', 'Madrid'), iban: new Iban('ES9121000418450200051332'))), 0);
    }

    private function version(ContainerInterface $c, string $id): int
    {
        return $this->service($c, InvoiceReaderInterface::class)->get($id)->invoice->version;
    }
}
