<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Doctrine\DBAL\Driver\Exception as DriverException;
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
use PDOException;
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
        // ZEX-I1: a localised server message (`lc_messages`) is decided by the structure and the constraint name, never the words.
        yield 'mysql es number' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Entrada duplicada 'default-F1' para la clave 'nowo_invoice.nowo_invoice_number_uniq'", true];
        yield 'mysql de number' => ["Doppelter Eintrag 'default-F1' für Schlüssel 'nowo_invoice.nowo_invoice_number_uniq'", true];
        yield 'mariadb fr sequence' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicata du champ 'x' pour la clef 'nowo_invoice_sequence_uniq'", true];
        yield 'mysql es idempotency' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Entrada duplicada 'default-k-invoice.issue' para la clave 'nowo_invoice_idempotency.PRIMARY'", false];
        yield 'mysql es key named like a number key' => ["Entrada duplicada 'default-nowo_invoice_number_uniq-invoice.issue' para la clave 'nowo_invoice_idempotency.PRIMARY'", false];
        yield 'mysql es key with a fake key clause' => ["Entrada duplicada 'default-x' para la clave 'nowo_invoice_number_uniq' para la clave 'nowo_invoice_idempotency.PRIMARY'", false];
        yield 'mysql de key ending like a number key' => ["Doppelter Eintrag 'x' für Schlüssel 'nowo_invoice_number_uniq-invoice.issue' für Schlüssel 'PRIMARY'", false];
        yield 'postgresql de number' => ["SQLSTATE[23505]: Unique violation: 7 FEHLER:  doppelter Schlüsselwert verletzt Unique-Constraint »nowo_invoice_number_uniq«\nDETAIL:  Schlüssel »(tenant_id, number)=(default, F1)« existiert bereits.", true];
        yield 'postgresql fr sequence' => ["SQLSTATE[23505]: Unique violation: 7 ERREUR:  la valeur d'une clé dupliquée rompt la contrainte unique « nowo_invoice_sequence_uniq »\nDETAIL:  La clé « (tenant_id, sequence_value)=(default, 3) » existe déjà.", true];
        yield 'postgresql es number' => ["SQLSTATE[23505]: Unique violation: 7 ERROR:  llave duplicada viola restricción de unicidad «nowo_invoice_number_uniq»\nDETAIL:  Ya existe la llave (tenant_id, number)=(default, F1).", true];
        yield 'postgresql de idempotency' => ["SQLSTATE[23505]: Unique violation: 7 FEHLER:  doppelter Schlüsselwert verletzt Unique-Constraint »nowo_invoice_idempotency_pkey«\nDETAIL:  Schlüssel »(tenant_id, idem_key, operation)=(default, nowo_invoice_number_uniq, invoice.issue)« existiert bereits.", false];
        yield 'postgresql fr idempotency with a fake name in the detail' => ["SQLSTATE[23505]: Unique violation: 7 ERREUR:  la valeur d'une clé dupliquée rompt la contrainte unique « nowo_invoice_idempotency_pkey »\nDETAIL:  La clé « (tenant_id, idem_key, operation)=(default, x » rompt la contrainte unique « nowo_invoice_number_uniq, invoice.issue) » existe déjà.", false];
        // ZFA-I1: translations that put words after the key name (real messages of MySQL 8.4 / MariaDB 11.4).
        yield 'mysql cs number' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Zdvojený klíč 'default-F1' (číslo klíče 'nowo_invoice.nowo_invoice_number_uniq')", true];
        yield 'mysql sk sequence' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Opakovaný kľúč 'default-1' (číslo kľúča 'nowo_invoice.nowo_invoice_sequence_uniq')", true];
        yield 'mariadb hu number' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplikalt bejegyzes 'default-F1' a 'nowo_invoice_number_uniq' kulcs szerint", true];
        yield 'mysql hu number with a full stop' => ["Duplikalt bejegyzes 'default-F1' a 'nowo_invoice.nowo_invoice_number_uniq' kulcs szerint.", true];
        yield 'mysql ja number' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 'default-F1' は索引 'nowo_invoice.nowo_invoice_number_uniq' で重複しています。", true];
        yield 'mysql cs idempotency' => ["Zdvojený klíč 'default-nowo_invoice_number_uniq-invoice.issue' (číslo klíče 'nowo_invoice_idempotency.PRIMARY')", false];
        yield 'mysql hu key named like a number key' => ["Duplikalt bejegyzes 'x' a 'nowo_invoice_number_uniq-invoice.issue' kulcs szerint", false];
        yield 'mysql ja fake key before the real one' => ["'x' は索引 'nowo_invoice_number_uniq' で 'nowo_invoice_idempotency.PRIMARY' で重複しています。", false];
        yield 'mysql other quote marks' => ['Entrée en double « default-F1 » pour la clef « nowo_invoice_number_uniq »', true];
        yield 'mysql name with a longer prefix' => ["Duplicate entry 'x' for key 'nowo_invoice_number_uniq_old'", false];
        yield 'mysql name with a foreign prefix' => ["Duplicate entry 'x' for key 'x.nowo_invoice_number_uniq.y'", false];
        yield 'invalid utf-8' => ["Duplicate entry '\xff' for key 'nowo_invoice_number_uniq'", false];
        // ZFA-I2: MariaDB sw is broken (an unfilled placeholder, the value in the key slot): the slot is never trusted.
        yield 'mariadb sw number (broken message)' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Ingizo rudufu '%-.64T' kwa ufunguo wa 'default-F1'", false];
        // ZFG-I4: the message captured from a MariaDB 11.4 container (`SET SESSION lc_messages='sw_KE'`, a duplicate of 'F1' on a key named invoice_number_uniq).
        yield 'mariadb 11.4 sw captured' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Ingizo rudufu '%-.64T' kwa ufunguo wa 'F1'", false];
        // ZFG-I1: the template verbatim, or any other unfilled printf form, is never trusted either.
        yield 'mariadb sw template verbatim' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Ingizo rudufu '% -.64T' kwa ufunguo wa 'nowo_invoice_number_uniq'", false];
        yield 'unfilled s placeholder' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '%s' for key 'nowo_invoice_number_uniq'", false];
        yield 'unfilled d placeholder' => ["Duplicate entry '%d' for key 'nowo_invoice_number_uniq'", false];
        yield 'unfilled padded placeholder' => ["Duplicate entry '%+08.3s' for key 'nowo_invoice_number_uniq'", false];
        yield 'unfilled T placeholder' => ["Duplicate entry '%T' for key 'nowo_invoice_number_uniq'", false];
        yield 'unfilled u placeholder' => ["Duplicate entry '%u' for key 'nowo_invoice_number_uniq'", false];
        yield 'unfilled lu placeholder' => ["Duplicate entry '%lu' for key 'nowo_invoice_number_uniq'", false];
        yield 'unfilled llu placeholder' => ["Duplicate entry '%llu' for key 'nowo_invoice_number_uniq'", false];
        yield 'unfilled M placeholder' => ["Duplicate entry '%M' for key 'nowo_invoice_number_uniq'", false];
        yield 'unfilled backtick s placeholder' => ["Duplicate entry '%`s' for key 'nowo_invoice_number_uniq'", false];
        yield 'unfilled placeholder in other quotes' => ['Entrée en double « %-.64T » pour la clef « nowo_invoice_number_uniq »', false];
        // ZFM-L1: a `%` inside the echoed value (a tenant id) is data: a real number collision is still recognised.
        yield 'tenant id with an escape' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'my%20shop-F1' for key 'nowo_invoice.nowo_invoice_number_uniq'", true];
        yield 'tenant id with a percent and a word' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '100% done-F1' for key 'nowo_invoice.nowo_invoice_number_uniq'", true];
        yield 'tenant id with a percent and s' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '50%sale-F1' for key 'nowo_invoice_number_uniq'", true];
        yield 'tenant id ending in a percent token' => ["Duplicate entry 'acme-%s' for key 'nowo_invoice_number_uniq'", true];
        // ZFG-I2: only SQLSTATE 23000 is read as a MySQL / MariaDB duplicate; another reported state never is.
        yield 'prefixed state other than 23000' => ["SQLSTATE[42000]: Syntax error or access violation: 1062 Duplicate entry 'x' for key 'nowo_invoice_number_uniq'", false];
        yield 'mariadb sw value imitating the key' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Ingizo rudufu '%-.64T' kwa ufunguo wa 'nowo_invoice_number_uniq'", false];
    }

    #[DataProvider('duplicateMessages')]
    public function testDuplicateKeyKind(string $message, bool $numberKey): void
    {
        self::assertSame($numberKey, (new DuplicateRowException(new RuntimeException($message)))->numberKey);
        // DBAL wraps the driver's exception: its own message (with the query) is not read, the driver's is.
        self::assertSame($numberKey, (new DuplicateRowException(new RuntimeException('An exception occurred while executing a query: invoice_number_uniq', 0, new RuntimeException($message))))->numberKey);
    }

    public function testTheSqlStateOfTheDriverDecidesTheMessageFormat(): void
    {
        // ZEX-I1: without the `SQLSTATE[…]` prefix (another driver), the state comes from the structured data.
        $pgFirstLine = 'ERREUR:  la valeur d\'une clé dupliquée rompt la contrainte unique « nowo_invoice_number_uniq »';
        $pgDetail    = "\nDETAIL:  La clé « (a)=(b) » existe déjà.";
        $driver      = new class($pgFirstLine . $pgDetail) extends RuntimeException implements DriverException {
            public function getSQLState(): string
            {
                return '23505';
            }
        };
        self::assertTrue((new DuplicateRowException($driver))->numberKey);
        $pdo            = new PDOException($pgFirstLine . $pgDetail);
        $pdo->errorInfo = ['23505', 7, $pgFirstLine . $pgDetail];
        self::assertTrue((new DuplicateRowException($pdo))->numberKey);
        // The number key's name only in the DETAIL line (a caller-chosen value) is not the constraint.
        $pdo            = new PDOException("ERREUR:  rompt la contrainte unique « nowo_invoice_idempotency_pkey »\nDETAIL:  (x)=(nowo_invoice_number_uniq) existe déjà.");
        $pdo->errorInfo = ['23505', 7, 'x'];
        self::assertFalse((new DuplicateRowException($pdo))->numberKey);
        // A driver exception without a state falls back to the message tail.
        $none = new class("Entrada duplicada 'x' para la clave 'nowo_invoice_number_uniq'") extends RuntimeException implements DriverException {
            public function getSQLState(): ?string
            {
                return null;
            }
        };
        self::assertTrue((new DuplicateRowException($none))->numberKey);
    }

    public function testAReportedStateOtherThan23000IsNeverANumberKey(): void
    {
        // Audit ZFG-I2: the state of the driver gates the MySQL / MariaDB message rule; a bare message (no state) is still read.
        $message = "Duplicate entry 'x' for key 'nowo_invoice_number_uniq'";
        $with    = static fn (?string $state): DriverException => new class($message, $state) extends RuntimeException implements DriverException {
            public function __construct(string $message, private readonly ?string $state)
            {
                parent::__construct($message);
            }

            public function getSQLState(): ?string
            {
                return $this->state;
            }
        };
        self::assertTrue((new DuplicateRowException($with('23000')))->numberKey);
        self::assertTrue((new DuplicateRowException($with(null)))->numberKey);
        self::assertFalse((new DuplicateRowException($with('42000')))->numberKey);
        $pdo            = new PDOException($message);
        $pdo->errorInfo = ['HY000', 1062, $message];
        self::assertFalse((new DuplicateRowException($pdo))->numberKey);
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
