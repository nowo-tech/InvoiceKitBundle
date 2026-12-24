<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Closure;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Nowo\InvoiceKitBundle\Application\DeliveryServiceInterface;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Application\Input\PaymentInput;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Application\Input\SettingsInput;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoicePaymentServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReminderServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Model\InvoicePayment;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceReminder;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestSeriesProvider;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\Host;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitRetryEvent;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function count;
use function str_repeat;
use function str_starts_with;

/**
 * Payments and reminders raced by different people on different connections (block D, REQ-RUNTIME-003): the unit locks
 * the existing invoice row and re-reads it under the lock before it records anything, never a shared or locking read
 * before its insert.
 *
 * - Interleaved on one invoice (every engine): bob's unit is rolled back after it locked the invoice; before its replay
 *   alice records a payment; bob's replay is refused under the lock (his version is stale; the webhook's amount is
 *   above what is left), nothing written.
 * - One idempotency key on two invoices (every engine): alice's payment of A commits between bob's attempts on B with
 *   the same key; bob's replay finds it and is refused (IDEMP_002) without writing on B.
 * - A reminder step claimed by another sweep between two attempts is not sent again (every engine).
 * - Held invoice row (MySQL, MariaDB, PostgreSQL): bob's payment of A ends in a 409-ready ConcurrencyConflict with
 *   nothing written, while alice's payment of invoice B goes through; an uncommitted payment of A on another connection
 *   never blocks a payment of B (no gap or key lock between them).
 */
final class PaymentRaceTest extends InvoiceTestCase
{
    private const CONFIG = ['series' => ['provider' => TestSeriesProvider::class], 'payments' => ['system_actor' => 'webhook']];

    public function testInterleavedPaymentsOfOneInvoiceAreCheckedUnderTheLock(): void
    {
        [$alice, $bob, $invoice] = $this->twoPeople();
        $version                 = $this->versionOn($bob, $invoice);
        $failed                  = $this->failFirstPaymentFlush($bob);
        $this->onRetry($bob, function () use ($alice, $invoice): void {
            $this->payOn($alice, $invoice, 7_000, 'alice-1');
        });
        try {
            $this->service($bob, InvoicePaymentServiceInterface::class)->record(new InvoiceId($invoice), self::input(7_000, 'bob-1'), $version);
            self::fail('Alice paid meanwhile: bob\'s form is stale.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STALE, $e->conflictCode);
        }
        self::assertTrue($failed->done);
        // The webhook (no version) raced the same way is refused on the amount left under the lock.
        $failed = $this->failFirstPaymentFlush($bob);
        $this->onRetry($bob, function () use ($alice, $invoice): void {
            $this->payOn($alice, $invoice, 1_000, 'alice-2');
        });
        try {
            $this->service($bob, InvoicePaymentServiceInterface::class)->recordFromGateway(TenantRef::default(), new InvoiceId($invoice), new Money(4_500, Currency::of('EUR')), 'stripe', 'pi_1', 'evt_1');
            self::fail('Only 41.00 are left.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::OVERPAYMENT, $e->inputCode);
        }
        self::assertTrue($failed->done);
        self::assertSame(4_100, $this->service($alice, InvoiceReaderInterface::class)->get($invoice)->invoice->outstandingMinor);
        self::assertCount(2, $this->service($alice, InvoicePaymentServiceInterface::class)->list(new InvoiceId($invoice)));
    }

    public function testOneKeyOnTwoInvoicesAnswersTheFirstPaymentOnly(): void
    {
        [$alice, $bob, $first] = $this->twoPeople();
        $second                = $this->issuedOn($alice);
        $failed                = $this->failFirstPaymentFlush($bob);
        $this->onRetry($bob, function () use ($alice, $first): void {
            $this->payOn($alice, $first, 1_000, 'shared-key');
        });
        try {
            $this->service($bob, InvoicePaymentServiceInterface::class)->record(new InvoiceId($second), self::input(1_000, 'shared-key'), $this->versionOn($bob, $second));
            self::fail('The key answered another request.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::IDEMPOTENCY_MISMATCH, $e->inputCode);
        }
        self::assertTrue($failed->done);
        self::assertSame([], $this->service($alice, InvoicePaymentServiceInterface::class)->list(new InvoiceId($second)));
        self::assertCount(1, $this->service($alice, InvoicePaymentServiceInterface::class)->list(new InvoiceId($first)));
    }

    public function testAReminderStepClaimedMeanwhileIsNotSentTwice(): void
    {
        [$alice, $bob, $invoice] = $this->twoPeople('2026-11-20');
        $this->service($alice, InvoiceSettingsServiceInterface::class)->update(new SettingsInput(6, null, null, new ReminderSettings(true)), 0);
        $failed = new class {
            public bool $done = false;

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if (!$this->done && $entity instanceof InvoiceReminder) {
                        $this->done = true;

                        throw new LockWaitTimeoutException(new class('Lock wait timeout exceeded', 'HY000', 1205) extends AbstractException {}, null);
                    }
                }
            }
        };
        $this->manager($bob)->getEventManager()->addEventListener(Events::onFlush, $failed);
        $first = null;
        $this->onRetry($bob, function () use ($alice, $invoice, &$first): void {
            $first ??= $this->service($alice, InvoiceReminderServiceInterface::class)->send(TenantRef::default(), new InvoiceId($invoice))->step;
        });
        $mails = count($this->state($alice)->mails) + count($this->state($bob)->mails);
        self::assertNull($this->service($bob, InvoiceReminderServiceInterface::class)->send(TenantRef::default(), new InvoiceId($invoice))->step);
        self::assertTrue($failed->done);
        self::assertSame(2, $first);
        // Alice's sweep sent the step once; bob's replay sent nothing.
        self::assertSame($mails + 1, count($this->state($alice)->mails) + count($this->state($bob)->mails));
    }

    public function testHeldInvoiceRowAnswersConflictAndOtherInvoicesGoOn(): void
    {
        $url = TestKernel::defaultDatabaseUrl();
        if (str_starts_with($url, 'sqlite')) {
            self::markTestSkipped('Row locks with a short lock wait need MySQL, MariaDB or PostgreSQL.');
        }
        $host = static function (ContainerConfigurator $container, string $url): void {
            $options = str_starts_with($url, 'mysql') ? [1002 => 'SET SESSION innodb_lock_wait_timeout = 1'] : [];
            $container->extension('doctrine', [
                'dbal' => ['url' => $url, 'options' => $options],
                'orm'  => ['entity_managers' => ['default' => ['connection' => 'default'], 'nowo_invoice_kit' => ['connection' => 'default']]],
            ]);
        };
        $this->c = $this->boot(self::CONFIG, $host);
        $this->issuer();
        $a                 = $this->issuedOn($this->c);
        $b                 = $this->issuedOn($this->c);
        $this->st()->actor = 'bob';
        $em                = $this->manager($this->c);
        $platform          = $em->getConnection()->getDatabasePlatform();
        self::assertTrue($platform instanceof AbstractMySQLPlatform || $platform instanceof PostgreSQLPlatform);
        if ($platform instanceof PostgreSQLPlatform) {
            $em->getConnection()->executeStatement("SET lock_timeout = '1s'");
        }
        $holder = DriverManager::getConnection($em->getConnection()->getParams());
        $holder->beginTransaction();
        $holder->fetchAllAssociative('SELECT id FROM nowo_invoice WHERE id = ? FOR UPDATE', [$a]);
        try {
            try {
                $this->payOn($this->c, $a, 1_000, 'held-1');
                self::fail('A lock conflict was expected.');
            } catch (ConcurrencyConflict $e) {
                self::assertFalse($e->committed);
            }
            // Invoice B is not blocked by the held row of A.
            $this->st()->actor = 'alice';
            $this->payOn($this->c, $b, 1_000, 'free-1');
        } finally {
            $holder->rollBack();
        }
        $payments = $this->service($this->c, InvoicePaymentServiceInterface::class);
        self::assertSame([], $payments->list(new InvoiceId($a)));
        self::assertCount(1, $payments->list(new InvoiceId($b)));
        // An uncommitted payment of A (its invoice row locked and the payment inserted, like a unit in flight) never
        // blocks bob's payment of B: no shared or gap lock between the two inserts.
        $holder->beginTransaction();
        $holder->fetchAllAssociative('SELECT id FROM nowo_invoice WHERE id = ? FOR UPDATE', [$a]);
        $holder->insert('nowo_invoice_payment', ['id' => '0193a0b4-1111-7aaa-8bbb-00000000000a', 'tenant_id' => 'default', 'invoice_id' => $a, 'paid_on' => '2026-11-29', 'amount_minor' => 100, 'currency' => 'EUR', 'method' => 'cash', 'actor_id' => 'carol', 'origin' => 'manual', 'idempotency_key' => 'inflight-1', 'request_hash' => str_repeat('0', 64), 'created_at' => '2026-11-29 10:00:00']);
        try {
            $this->st()->actor = 'bob';
            $this->payOn($this->c, $b, 1_000, 'free-2');
        } finally {
            $holder->rollBack();
            $holder->close();
        }
        self::assertCount(2, $payments->list(new InvoiceId($b)));
        self::assertSame([], $payments->list(new InvoiceId($a)));
        $this->payOn($this->c, $a, 1_000, 'held-1');
        self::assertCount(1, $payments->list(new InvoiceId($a)));
    }

    /**
     * Kernel A (alice, with an issued invoice of 121.00 sent to its customer) and kernel B (bob) on its own connection.
     *
     * @return array{ContainerInterface, ContainerInterface, string}
     */
    private function twoPeople(?string $due = null): array
    {
        $alice   = $this->boot(self::CONFIG, Host::standard());
        $this->c = $alice;
        $this->issuer();
        $invoice                  = $this->issuedOn($alice, $due);
        $bob                      = $this->boot(self::CONFIG, Host::standard(), [], false);
        $this->state($bob)->actor = 'bob';

        return [$alice, $bob, $invoice];
    }

    private function issuedOn(ContainerInterface $container, ?string $due = null): string
    {
        $id = $this->service($container, InvoiceDraftServiceInterface::class)->createBlank(new DraftInput(customer: self::customer(), dueDate: $due === null ? null : new DateImmutable($due), lines: [new DraftLineInput('Work', 10_000, 10_000, 210_000)]));
        $this->service($container, InvoiceIssuerServiceInterface::class)->issue($id, $this->versionOn($container, $id), new IssueOptions());
        $this->service($container, DeliveryServiceInterface::class)->send($id, new SendInput(['buyer@example.com']));

        return $id;
    }

    private function payOn(ContainerInterface $container, string $invoice, int $minor, string $key): void
    {
        $this->service($container, InvoicePaymentServiceInterface::class)->record(new InvoiceId($invoice), self::input($minor, $key), $this->versionOn($container, $invoice));
    }

    private static function input(int $minor, string $key): PaymentInput
    {
        return new PaymentInput(new Money($minor, Currency::of('EUR')), new DateImmutable('2026-11-29'), PaymentMethod::Transfer, $key);
    }

    private function versionOn(ContainerInterface $container, string $id): int
    {
        return $this->service($container, InvoiceReaderInterface::class)->get($id)->invoice->version;
    }

    /**
     * Bob's next payment unit fails once at its flush (after the invoice's lock) and is rolled back.
     *
     * @return object{done: bool}
     */
    private function failFirstPaymentFlush(ContainerInterface $container): object
    {
        $failed = new class {
            public bool $done = false;

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if (!$this->done && $entity instanceof InvoicePayment) {
                        $this->done = true;

                        throw new LockWaitTimeoutException(new class('Lock wait timeout exceeded', 'HY000', 1205) extends AbstractException {}, null);
                    }
                }
            }
        };
        $this->manager($container)->getEventManager()->addEventListener(Events::onFlush, $failed);

        return $failed;
    }

    /**
     * Runs `$between` once, between the rolled-back attempt of a unit of `$container` and its replay.
     */
    private function onRetry(ContainerInterface $container, Closure $between): void
    {
        $done = false;
        $this->dispatcher($container)->addListener(WriteUnitRetryEvent::class, static function () use ($between, &$done): void {
            if (!$done) {
                $done = true;
                $between();
            }
        });
    }

    private function manager(ContainerInterface $container): EntityManagerInterface
    {
        $em = $container->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function dispatcher(ContainerInterface $container): EventDispatcherInterface
    {
        $inner = $container->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $inner);
        $dispatcher = $inner->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }
}
