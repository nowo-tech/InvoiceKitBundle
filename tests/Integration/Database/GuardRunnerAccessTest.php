<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\InvoiceAccess;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceLine;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceSettings;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceTaxGroup;
use Nowo\InvoiceKitBundle\Domain\Model\StoredDocument;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Tests\Fixtures\HostEntity\HostNote;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestSeriesProvider;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function dirname;

/**
 * The persistence guard of issued invoices (contract §11, SC-002), the transaction runner on both host kinds, and
 * access resolution.
 */
final class GuardRunnerAccessTest extends InvoiceTestCase
{
    public function testGuardRefusesFiscalChangesAndAllowsTheExceptions(): void
    {
        $this->kit();
        $this->issuer();
        $id = $this->draft();
        $this->issue($id);
        $em  = $this->em();
        $now = new DateTimeImmutable();

        $invoice = $this->load($id);
        (new ReflectionProperty(Invoice::class, 'netMinor'))->setValue($invoice, 1);
        $this->refused($em);

        $invoice = $this->load($id);
        $invoice->changeInternalNotes('allowed', $now);
        $em->flush();

        // The lifecycle moves are keyed by document type: an invoice is never `converted`, a pro-forma never `voided`.
        $invoice = $this->load($id);
        (new ReflectionProperty(Invoice::class, 'lifecycle'))->setValue($invoice, 'converted');
        $this->refused($em);
        $proforma = $this->drafts()->createBlank(new DraftInput(customer: self::customer(), lines: [new DraftLineInput('Estimate', 10_000, 100, 210_000)], type: DocumentType::Proforma));
        $this->issue($proforma);
        $invoice = $this->load($proforma);
        (new ReflectionProperty(Invoice::class, 'lifecycle'))->setValue($invoice, 'voided');
        $this->refused($em);

        $em->clear();
        $line = $em->getRepository(InvoiceLine::class)->findOneBy(['invoiceId' => $id]);
        self::assertInstanceOf(InvoiceLine::class, $line);
        $em->remove($line);
        $this->refused($em);

        $em->persist(new InvoiceLine('00000000-0000-7000-8000-000000000001', 'default', $id, 9, 'x', 10_000, 1, 1, TaxCategory::Standard, 210_000, SupplyKind::Services));
        $this->refused($em);

        $group = $em->getRepository(InvoiceTaxGroup::class)->findOneBy(['invoiceId' => $id]);
        self::assertInstanceOf(InvoiceTaxGroup::class, $group);
        (new ReflectionProperty(InvoiceTaxGroup::class, 'taxMinor'))->setValue($group, 1);
        $this->refused($em);

        $invoice = $this->load($id);
        $em->remove($invoice);
        $this->refused($em);

        $document = $em->find(StoredDocument::class, $id);
        self::assertInstanceOf(StoredDocument::class, $document);
        (new ReflectionProperty(StoredDocument::class, 'locale'))->setValue($document, 'xx');
        $this->refused($em);

        $document = $em->find(StoredDocument::class, $id);
        self::assertInstanceOf(StoredDocument::class, $document);
        $em->remove($document);
        $this->refused($em);

        // The retention exceptions: redaction with redacted_at, document removal with the row deleted.
        $invoice = $this->load($id);
        $invoice->redactCustomer('Redacted', $now);
        $invoice->markDocumentRemoved($now);
        $store = $this->service($this->c, InvoiceDocumentStoreInterface::class);
        $store->remove(new TenantRef('default'), $id);
        $store->remove(new TenantRef('default'), '00000000-0000-7000-8000-000000000009');
        $em->flush();
        self::assertNull($store->get(new TenantRef('default'), $id));
        self::assertSame(PdfStatus::Removed, $this->reader()->get($id)->invoice->pdf);

        // An insert-only store keeps the first bytes.
        $store->put(new TenantRef('default'), $id, new RenderedPdf('%PDF-one'), 'en');
        $em->flush();
        $store->put(new TenantRef('default'), $id, new RenderedPdf('%PDF-two'), 'en');
        $em->flush();
        self::assertSame('%PDF-one', $store->get(new TenantRef('default'), $id));
    }

    public function testRunnerRefusesNestedWritesAndMapsDuplicates(): void
    {
        $this->kit();
        $id     = $this->draft();
        $runner = $this->inner(TransactionRunnerInterface::class);
        $em     = $this->em();
        $em->getConnection()->beginTransaction();
        self::assertSame($id, $this->reader()->get($id)->invoice->id);
        try {
            $this->draft();
            self::fail('Nested write refused.');
        } catch (LogicException) {
        }
        $em->getConnection()->rollBack();

        try {
            $runner->write(static function () use ($em): void {
                $em->getConnection()->executeStatement("INSERT INTO nowo_invoice_settings (tenant_id, retention_years, version, updated_at) VALUES ('default', 6, 1, '2026-01-01 00:00:00')");
                $em->persist(new InvoiceSettings('default', 6, null, null, new DateTimeImmutable()));
            });
            self::fail('Duplicate expected.');
        } catch (DuplicateRowException) {
        }
        try {
            $runner->write(static function (): never {
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
        }
        self::assertSame(1, $this->reader()->list(new InvoiceListQuery())->total);
    }

    public function testPrivateManagerIsClosedAndResetAfterAFailure(): void
    {
        $host = static function (ContainerConfigurator $container, string $url): void {
            $container->extension('doctrine', [
                'dbal' => ['url' => $url],
                'orm'  => ['default_entity_manager' => 'default', 'entity_managers' => ['default' => ['connection' => 'default'], 'nowo_invoice_kit' => ['connection' => 'default']]],
            ]);
        };
        $this->c  = $this->boot(['series' => ['provider' => TestSeriesProvider::class]], $host);
        $doctrine = $this->c->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        self::assertNotSame($doctrine->getManager(), $this->em());
        $runner = $this->inner(TransactionRunnerInterface::class);
        try {
            $runner->write(static function (): never {
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        $this->issuer();
        self::assertSame('F2026-00001', $this->issue($this->draft())->number);
    }

    public function testSharedHostIssuesAndRefusesPendingHostChanges(): void
    {
        $host = static function (ContainerConfigurator $container, string $url): void {
            $container->extension('doctrine', [
                'dbal' => ['url' => $url],
                'orm'  => ['entity_managers' => ['default' => ['connection' => 'default', 'mappings' => ['Host' => ['type' => 'attribute', 'dir' => dirname(__DIR__, 2) . '/Fixtures/HostEntity', 'prefix' => 'Nowo\InvoiceKitBundle\Tests\Fixtures\HostEntity', 'is_bundle' => false]]]]],
            ]);
        };
        $this->c = $this->boot(['doctrine' => ['entity_manager' => null], 'series' => ['provider' => TestSeriesProvider::class]], $host);
        $this->issuer();
        $em   = $this->em();
        $note = new HostNote('n1', 'kept');
        $em->persist($note);
        $em->flush();
        $id = $this->draft();
        self::assertSame('F2026-00001', $this->issue($id)->number);
        self::assertTrue($em->contains($note));
        $note->text = 'pending';
        try {
            $this->draft();
            self::fail('Pending host changes refused.');
        } catch (LogicException) {
        }
        $em->flush();
        $this->draft();
    }

    public function testAccessResolution(): void
    {
        $this->kit();
        $access = $this->service($this->c, InvoiceAccess::class);
        self::assertTrue($access->can(InvoicePermission::View));
        $this->st()->zone = 'Not/AZone';
        self::assertSame(date_default_timezone_get(), $access->context()->zone);
        self::assertSame('web', $access->context()->channel());
        $this->st()->grants['issue'] = false;
        self::assertFalse($access->can(InvoicePermission::Issue));
        try {
            $this->draft();
            self::fail('Denied.');
        } catch (AccessDeniedException $e) {
            self::assertSame(InvoicePermission::Issue, $e->permission);
        }
        $this->st()->actor = null;
        $this->assertNotAvailable($access);
        $this->st()->actor = 'alice';
        $this->st()->gate  = false;
        $this->assertNotAvailable($access);
        $this->st()->gate   = true;
        $this->st()->tenant = null;
        $this->assertNotAvailable($access);
    }

    private function assertNotAvailable(InvoiceAccess $access): void
    {
        try {
            $access->context();
            self::fail('404 expected.');
        } catch (NotAvailableException) {
        }
    }

    private function em(): EntityManagerInterface
    {
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function load(string $id): Invoice
    {
        $em = $this->em();
        $em->clear();
        $invoice = $em->find(Invoice::class, $id);
        self::assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    private function refused(EntityManagerInterface $em): void
    {
        try {
            $em->flush();
            self::fail('The guard must refuse the flush.');
        } catch (InvoiceLockedException) {
        }
        $em->clear();
    }
}
