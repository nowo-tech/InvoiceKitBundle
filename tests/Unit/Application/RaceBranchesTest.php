<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\DocumentService;
use Nowo\InvoiceKitBundle\Application\Input\SettingsInput;
use Nowo\InvoiceKitBundle\Application\InvoiceAccess;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerService;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsService;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use Nowo\InvoiceKitBundle\Application\Port\IdGeneratorInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceTextsInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\SeriesCatalogue;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAuditSinkInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceBrandProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceFeatureGateInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSecretBoxInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSeriesProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxIdValidatorInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxRateCatalogueInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\CallOrigin;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Throwable;

/**
 * The branches only a racing writer reaches: a unique key refusing the issue's number or a first settings row, and a
 * lock conflict in the issue's second unit (CONFLICT_002).
 */
final class RaceBranchesTest extends TestCase
{
    /** @var list<AuditEntry> */
    private array $audit = [];

    public function testDuplicateNumberIsNumberTakenAndAudited(): void
    {
        $service = $this->issuerService($this->runner(new DuplicateRowException(new RuntimeException('dup'))), $this->runner(null));
        try {
            $service->issue('0193a1b2-0000-7000-8000-000000000001', 1);
            self::fail('Expected a conflict.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::NUMBER_TAKEN, $e->conflictCode);
            self::assertSame(['reason' => 'series_overlap', 'series' => 'default'], $e->details);
        }
        self::assertSame('invoice.number_taken', $this->audit[0]->action);
    }

    public function testLockConflictInTheStoreUnitIsCommitted(): void
    {
        $conflict = new ConcurrencyConflict(3, TransientFailureKind::Deadlock, 2, new RuntimeException('deadlock'));
        $service  = $this->issuerService($this->runner(null, ['F1', 2, []]), $this->runner(null, null, $conflict));
        try {
            $service->issue('0193a1b2-0000-7000-8000-000000000001', 1);
            self::fail('Expected a conflict.');
        } catch (ConcurrencyConflict $e) {
            self::assertTrue($e->committed);
            self::assertNull($e->retryAfterSeconds());
        }
    }

    public function testRacingFirstSettingsRowIsStale(): void
    {
        $kit      = $this->kit($this->runner(new DuplicateRowException(new RuntimeException('dup'))));
        $settings = new InvoiceSettingsService($kit, $this->createStub(InvoiceIssuerProviderInterface::class), $this->createStub(InvoiceTaxIdValidatorInterface::class), $this->createStub(InvoiceSecretBoxInterface::class));
        $this->expectException(ConflictException::class);
        $settings->update(new SettingsInput(6), 0);
    }

    private function issuerService(TransactionRunnerInterface $runner, TransactionRunnerInterface $documentsRunner): InvoiceIssuerService
    {
        $kit     = $this->kit($runner);
        $issuers = $this->createStub(InvoiceIssuerProviderInterface::class);
        $issuers->method('issuerOf')->willReturn(new IssuerProfile('Seller', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 1', null, '28013', 'Madrid')));
        $series = $this->createStub(InvoiceSeriesProviderInterface::class);
        $series->method('seriesFor')->willReturn([]);
        $rates = $this->createStub(InvoiceTaxRateCatalogueInterface::class);
        $rates->method('rates')->willReturn([]);
        $documents = new DocumentService($kit->store, $documentsRunner, $this->createStub(InvoiceDocumentStoreInterface::class), $this->createStub(InvoiceBrandProviderInterface::class), $this->createStub(InvoiceSecretBoxInterface::class), $kit->sink, new MockClock());

        return new InvoiceIssuerService($kit, new SeriesCatalogue($series, ['invoice' => 'F{YYYY}-{NUM:5}']), $issuers, $rates, $this->createStub(InvoiceSecretBoxInterface::class), $this->createStub(InvoiceTextsInterface::class), $documents);
    }

    private function kit(TransactionRunnerInterface $runner): KitSupport
    {
        $caller = $this->createStub(InvoiceCallerInterface::class);
        $caller->method('tenant')->willReturn(TenantRef::default());
        $caller->method('actor')->willReturn(new ActorRef('alice'));
        $caller->method('isGranted')->willReturn(true);
        $caller->method('origin')->willReturn(new CallOrigin());
        $gate = $this->createStub(InvoiceFeatureGateInterface::class);
        $gate->method('isEnabled')->willReturn(true);
        $tenants = $this->createStub(InvoiceTenantResolverInterface::class);
        $tenants->method('timeZoneOf')->willReturn('UTC');
        $store = $this->createStub(InvoiceStoreInterface::class);
        $store->method('invoice')->willReturn(new Invoice('0193a1b2-0000-7000-8000-000000000001', 'default', 'invoice', 'default', 'F', 'EUR', 2, 'en', 'alice', new DateTimeImmutable()));
        $sink = $this->createStub(InvoiceAuditSinkInterface::class);
        $sink->method('record')->willReturnCallback(function (AuditEntry $entry): void {
            $this->audit[] = $entry;
        });

        return new KitSupport(new InvoiceAccess($caller, $gate, $tenants, new MockClock()), $store, $runner, $this->createStub(IdGeneratorInterface::class), $sink);
    }

    /**
     * A runner whose writes throw `$writeFailure` (or answer `$writeResult`) and whose reads run, or throw `$readFailure`.
     */
    private function runner(?Throwable $writeFailure, mixed $writeResult = null, ?Throwable $readFailure = null): TransactionRunnerInterface
    {
        return new class($writeFailure, $writeResult, $readFailure) implements TransactionRunnerInterface {
            public function __construct(private readonly ?Throwable $writeFailure, private readonly mixed $writeResult, private readonly ?Throwable $readFailure)
            {
            }

            public function write(callable $work): mixed
            {
                if ($this->writeFailure instanceof Throwable) {
                    throw $this->writeFailure;
                }

                return $this->writeResult;
            }

            public function read(callable $work): mixed
            {
                if ($this->readFailure instanceof Throwable) {
                    throw $this->readFailure;
                }

                return $work();
            }
        };
    }
}
