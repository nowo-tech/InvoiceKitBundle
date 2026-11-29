<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\DeliveryService;
use Nowo\InvoiceKitBundle\Application\DocumentService;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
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
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceMailSenderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSecretBoxInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSeriesProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxIdValidatorInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxRateCatalogueInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\CallOrigin;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceOutgoingMail;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSentMailRef;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $service = $this->issuerService($this->runner(new DuplicateRowException(new RuntimeException("SQLSTATE[23000]: Duplicate entry 'default-F2026-00001' for key 'nowo_invoice_number_uniq'"))), $this->runner(null));
        try {
            $service->issue('0193a1b2-0000-7000-8000-000000000001', 1);
            self::fail('Expected a conflict.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::NUMBER_TAKEN, $e->conflictCode);
            self::assertSame(['reason' => 'series_overlap', 'series' => 'default'], $e->details);
        }
        self::assertSame('invoice.number_taken', $this->audit[0]->action);
    }

    public function testAnotherDuplicateKeyIsNotANumberTaken(): void
    {
        // An idempotency key of a concurrent API call: rethrown as is (the API replays it), never INV_005.
        $duplicate = new DuplicateRowException(new RuntimeException('SQLSTATE[23505]: duplicate key value violates unique constraint "nowo_invoice_idempotency_pkey"'));
        $service   = $this->issuerService($this->runner($duplicate), $this->runner(null));
        try {
            $service->issue('0193a1b2-0000-7000-8000-000000000001', 1);
            self::fail('Expected the duplicate.');
        } catch (Throwable $e) {
            self::assertSame($duplicate, $e);
        }
        self::assertSame([], $this->audit);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function duplicateMessages(): iterable
    {
        yield 'mysql number' => ["Duplicate entry 'default-F1' for key 'nowo_invoice.nowo_invoice_number_uniq'", true];
        yield 'mariadb sequence' => ["Duplicate entry 'x' for key 'nowo_invoice_sequence_uniq'", true];
        yield 'postgresql number' => ['duplicate key value violates unique constraint "nowo_invoice_number_uniq"', true];
        yield 'sqlite number' => ['UNIQUE constraint failed: nowo_invoice.tenant_id, nowo_invoice.number', true];
        yield 'sqlite sequence' => ['UNIQUE constraint failed: nowo_invoice.tenant_id, nowo_invoice.document_type, nowo_invoice.series_key, nowo_invoice.period_key, nowo_invoice.sequence_value', true];
        yield 'mariadb idempotency' => ["Duplicate entry 'default-k-invoice.issue' for key 'PRIMARY'", false];
        yield 'sqlite idempotency' => ['UNIQUE constraint failed: nowo_invoice_idempotency.tenant_id, nowo_invoice_idempotency.idem_key', false];
        yield 'sqlite settings' => ['UNIQUE constraint failed: nowo_invoice_settings.tenant_id', false];
        // ZEV-v-I1: the duplicated values are never read, only the constraint name (or the SQLite columns).
        yield 'pdo mysql number' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'default-F1' for key 'nowo_invoice.nowo_invoice_number_uniq'", true];
        yield 'pdo sqlite number' => ['SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: nowo_invoice.tenant_id, nowo_invoice.number', true];
        yield 'pdo postgresql number' => ["SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"nowo_invoice_number_uniq\"\nDETAIL:  Key (tenant_id, number)=(default, F1) already exists.", true];
        yield 'mysql key named like a number key' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'default-invoice_number_uniq-invoice.issue' for key 'nowo_invoice_idempotency.PRIMARY'", false];
        yield 'mysql key with a fake key clause' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'default-x' for key 'nowo_invoice_number_uniq-invoice.issue' for key 'PRIMARY'", false];
        yield 'mysql key with a fake constraint' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'default-duplicate key value violates unique constraint \"nowo_invoice_number_uniq\"-invoice.issue' for key 'PRIMARY'", false];
        yield 'mariadb key named like a column' => ["Duplicate entry 'default-x-invoice.number-invoice.issue' for key 'PRIMARY'", false];
        yield 'postgresql key in the detail' => ["SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"nowo_invoice_idempotency_pkey\"\nDETAIL:  Key (tenant_id, idem_key, operation)=(default, invoice_number_uniq, invoice.issue) already exists.", false];
        yield 'postgresql key with a fake key clause' => ["ERROR:  duplicate key value violates unique constraint \"nowo_invoice_idempotency_pkey\"\nDETAIL:  Key (tenant_id, idem_key, operation)=(default, x' for key 'nowo_invoice_number_uniq, invoice.issue) already exists.", false];
        yield 'unknown message' => ['x-invoice.number invoice_number_uniq', false];
    }

    #[DataProvider('duplicateMessages')]
    public function testDuplicateKeyKind(string $message, bool $numberKey): void
    {
        self::assertSame($numberKey, (new DuplicateRowException(new RuntimeException($message)))->numberKey);
        // DBAL wraps the driver's exception: its own message (with the query) is not read, the driver's is.
        self::assertSame($numberKey, (new DuplicateRowException(new RuntimeException('An exception occurred while executing a query: invoice_number_uniq', 0, new RuntimeException($message))))->numberKey);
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

    public function testLockConflictWhileRecordingASendIsCommitted(): void
    {
        // Unit 1 answers the mail, the mail leaves, unit 2 (the delivery record) hits a final lock conflict: the answer
        // is "committed" (CONFLICT_002), never a retryable CONFLICT_001 that would mail the customer twice.
        $mail     = new InvoiceOutgoingMail(TenantRef::default(), '0193a1b2-0000-7000-8000-000000000001', 'F1', ['a@example.com'], 'Invoice F1', 'Body', 'en', 'F1.pdf', '%PDF-1.4');
        $conflict = new ConcurrencyConflict(3, TransientFailureKind::Deadlock, 2, new RuntimeException('deadlock'));
        $runner   = new class($mail, $conflict) implements TransactionRunnerInterface {
            private int $writes = 0;

            public function __construct(private readonly mixed $mail, private readonly ConcurrencyConflict $conflict)
            {
            }

            public function write(callable $work): mixed
            {
                return ++$this->writes === 1 ? $this->mail : throw $this->conflict;
            }

            public function read(callable $work): mixed
            {
                return $work();
            }
        };
        $sender = $this->createMock(InvoiceMailSenderInterface::class);
        $sender->expects(self::once())->method('send')->willReturn(new InvoiceSentMailRef('m1'));
        $service = new DeliveryService($this->kit($runner), $this->createStub(InvoiceDocumentStoreInterface::class), $this->createStub(InvoiceTextsInterface::class), $sender);
        try {
            $service->send('0193a1b2-0000-7000-8000-000000000001', new SendInput(['a@example.com']));
            self::fail('Expected a conflict.');
        } catch (ConcurrencyConflict $e) {
            self::assertTrue($e->committed);
            self::assertSame($conflict, $e->getPrevious());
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
