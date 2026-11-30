<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\InvoiceKitBundle\Application\DocumentService;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Application\Input\SettingsInput;
use Nowo\InvoiceKitBundle\Application\InvoiceReader;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\SeriesCatalogue;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAuditSinkInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceBrandProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSecretBoxInterface;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestDoubles;

/**
 * Stored documents (render, retry, tamper check) and sending (FR-011 / FR-012).
 */
final class DocumentDeliveryTest extends InvoiceTestCase
{
    public function testFailedRenderIsRetried(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->failRender = true;
        $id                     = $this->draft();
        self::assertSame(PdfStatus::Failed, $this->issue($id)->pdf);
        self::assertSame(0, $this->documents()->retry(null, 10));
        self::assertSame(PdfStatus::Failed, $this->reader()->get($id)->invoice->pdf);
        $this->st()->failRender = false;
        self::assertSame(1, $this->documents()->retry(new TenantRef('default'), 10));
        self::assertSame(PdfStatus::Stored, $this->reader()->get($id)->invoice->pdf);
        self::assertSame(PdfStatus::Stored, $this->documents()->store(new TenantRef('default'), $id));
        self::assertSame(PdfStatus::None, $this->documents()->store(new TenantRef('default'), '00000000-0000-7000-8000-000000000000'));
    }

    public function testConcurrentStoreKeepsTheFirstDocument(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->failRender = true;
        $id                     = $this->draft();
        $this->issue($id);
        $this->st()->failRender = false;
        $this->st()->onRender   = function () use ($id): void {
            self::assertSame(PdfStatus::Stored, $this->documents()->store(new TenantRef('default'), $id));
        };
        self::assertSame(PdfStatus::Stored, $this->documents()->store(new TenantRef('default'), $id));
    }

    public function testTheHashOfTheKeptBytesIsRecorded(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->failRender = true;
        $id                     = $this->draft();
        $this->issue($id);
        $tenant = new TenantRef('default');
        // An earlier render that a store kept although its unit failed (a store outside the kit's transaction).
        $old   = new RenderedPdf('%PDF-1.4 an earlier render');
        $store = $this->inner(InvoiceDocumentStoreInterface::class);
        $this->inner(TransactionRunnerInterface::class)->write(static function () use ($store, $tenant, $id, $old): void {
            $store->put($tenant, $id, $old, 'es');
        });
        $this->st()->failRender = false;
        self::assertSame(PdfStatus::Stored, $this->documents()->store($tenant, $id));
        // The store kept the first bytes: the invoice records their hash, so the download passes the hash check.
        $pdf = $this->reader()->pdf($id);
        self::assertSame($old->bytes, $pdf->bytes);
        self::assertSame($old->hash->value, $pdf->hash);
    }

    public function testStalePendingIsPickedAndNoRendererFails(): void
    {
        $this->kit(['documents' => ['renderer' => null]]);
        $this->issuer(new IssuerProfile('Seller SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 1', null, '28013', 'Madrid')));
        $id = $this->draft();
        self::assertSame(PdfStatus::Failed, $this->issue($id)->pdf);
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement("UPDATE nowo_invoice SET pdf_status = 'pending'");
        self::assertSame(0, $this->documents()->retry(null, 10, 300));
        $this->clock()->modify('+10 minutes');
        self::assertSame(0, $this->documents()->retry(null, 10, 300));
        self::assertSame(PdfStatus::Failed, $this->reader()->get($id)->invoice->pdf);
    }

    public function testUnreadableSnapshotIbanStillRenders(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->failRender = true;
        $id                     = $this->draft();
        $this->issue($id);
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement("UPDATE nowo_invoice SET issuer_iban_sealed = 'garbage'");
        $this->st()->failRender = false;
        self::assertSame(PdfStatus::Stored, $this->documents()->store(new TenantRef('default'), $id));
        $rendered = $this->st()->rendered;
        self::assertNull($rendered[0]->issuer->iban);
    }

    public function testSendRules(): void
    {
        $this->kit(['rate_limits' => ['send' => ['limit' => 3, 'interval' => '1 hour']]]);
        $this->issuer();
        $this->settings()->update(new SettingsInput(6, 'Invoice {number}', "Total {total}\nDue {due_date}"), 0);
        $draft = $this->draft();
        try {
            $this->delivery()->send($draft, new SendInput(['a@example.com']));
            self::fail('INV_002 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        try {
            $this->delivery()->send($draft, new SendInput([], "a\nb", "\x01", 'xx'));
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['recipients' => 'error.recipients', 'subject' => 'error.subject', 'body' => 'error.text', 'locale' => 'error.locale'], $e->errors);
        }
        try {
            $this->delivery()->send($draft, new SendInput(['not-an-email']));
            self::fail('422 expected.');
        } catch (InvalidInputException) {
        }
        $this->issue($draft);
        $this->st()->failMail = true;
        try {
            $this->delivery()->send($draft, new SendInput(['a@example.com']));
            self::fail('503 expected.');
        } catch (UnavailableException $e) {
            self::assertSame(UnavailableException::SENDING, $e->unavailableCode);
        }
        self::assertSame(DeliveryStatus::NotSent, $this->reader()->get($draft)->invoice->delivery);
        $this->st()->failMail = false;
        $this->delivery()->send($draft, new SendInput(['a@example.com', 'a@example.com'], null, null, 'es'));
        $mail = $this->st()->mails[0];
        self::assertSame('Invoice F2026-00001', $mail->subject);
        self::assertStringContainsString('121.00 EUR', $mail->body);
        self::assertSame(['a@example.com'], $mail->recipients);
        self::assertSame('seller@example.com', $mail->replyTo);
        self::assertCount(1, $this->reader()->get($draft)->deliveries);
        self::assertTrue($this->delivery()->canSend());
    }

    public function testSendWaitsForTheStoredDocumentAndChecksItsHash(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->failRender = true;
        $id                     = $this->draft();
        $this->issue($id);
        try {
            $this->delivery()->send($id, new SendInput(['a@example.com']));
            self::fail('INV_011 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::PDF_NOT_READY, $e->conflictCode);
            self::assertSame(2, $e->retryAfter);
        }
        $this->st()->failRender = false;
        $this->documents()->retry(null, 5);
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement('UPDATE nowo_invoice_document SET content = ?', ['%PDF-tampered']);
        try {
            $this->delivery()->send($id, new SendInput(['a@example.com']));
            self::fail('Tampered expected.');
        } catch (DocumentTamperedException) {
        }
        try {
            $this->reader()->pdf($id);
            self::fail('Tampered expected.');
        } catch (DocumentTamperedException) {
        }
        self::assertContains('invoice.document_tampered', array_map(static fn (AuditEntry $e): string => $e->action, $this->st()->audit));
    }

    public function testWithoutALoggerAFailedRenderStillLeavesTheDocumentFailed(): void
    {
        // Audit ZFG-I3: a missing `logger` service passes null (`nullOnInvalid()`): the document service falls back to a null logger.
        $this->kit();
        $this->issuer();
        $this->st()->failRender = true;
        $id                     = $this->draft();
        $this->issue($id);
        $documents = new DocumentService(
            $this->inner(InvoiceStoreInterface::class),
            $this->inner(TransactionRunnerInterface::class),
            $this->inner(InvoiceDocumentStoreInterface::class),
            $this->inner(InvoiceBrandProviderInterface::class),
            $this->inner(InvoiceSecretBoxInterface::class),
            $this->inner(InvoiceAuditSinkInterface::class),
            $this->clock(),
            $this->inner(TestDoubles::class),
            null,
            null,
        );
        self::assertSame(PdfStatus::Failed, $documents->store(new TenantRef('default'), $id));
    }

    public function testWithoutALoggerATamperedDocumentIsStillRefused(): void
    {
        // Audit ZFG-I3: the reader falls back to a null logger when the `logger` service is missing.
        $this->kit();
        $this->issuer();
        $id = $this->draft();
        $this->issue($id);
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement('UPDATE nowo_invoice_document SET content = ?', ['%PDF-tampered']);
        $reader = new InvoiceReader(
            $this->inner(KitSupport::class),
            $this->inner(SeriesCatalogue::class),
            $this->inner(InvoiceDocumentStoreInterface::class),
            $this->inner(InvoiceIssuerProviderInterface::class),
            [],
            null,
        );
        $this->expectException(DocumentTamperedException::class);
        $reader->pdf($id);
    }

    public function testNoSenderIsUnavailable(): void
    {
        $this->kit(['mail' => ['sender' => null]]);
        self::assertFalse($this->delivery()->canSend());
        $this->expectException(UnavailableException::class);
        $this->delivery()->send($this->draft(), new SendInput(['a@example.com']));
    }

    public function testDefaultTemplateIsTranslated(): void
    {
        $this->kit();
        $this->issuer();
        $id = $this->draft(new DraftInput(customer: self::customer(), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $this->issue($id);
        $this->delivery()->send($id, new SendInput(['a@example.com']));
        self::assertStringContainsString('F2026-00001', $this->st()->mails[0]->subject . $this->st()->mails[0]->body);
        self::assertSame('F2026-00001.pdf', $this->st()->mails[0]->fileName);
    }
}
