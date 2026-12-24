<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Application\Input\RectificationInput;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\RectificationServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Read\IssueOutcome;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestSeriesProvider;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\Host;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitRetryEvent;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function str_starts_with;

/**
 * Two rectifying invoices of one original issued at the same time by different people (block B, REQ-RUNTIME-003): the
 * rectifying unit locks the original's row after its own draft, re-reads it under the lock and checks the cumulative
 * limit there, so the second one never passes on a stale read.
 *
 * - Interleaved (every engine): bob's unit is rolled back by a retryable error after it locked the original; before its
 *   replay alice issues her rectifying invoice on the other connection; bob's replay re-reads the original under the
 *   lock and is refused (INV_014) without drawing a number.
 * - A full one raced by an increase (every engine): bob's full rectifying unit is replayed after alice issued an
 *   increase; under the lock the original is no longer untouched and the full one is refused (INV_014).
 * - Held lock (MySQL, MariaDB, PostgreSQL): another connection holds the original's row; bob's issue waits, is replayed
 *   and ends in a 409-ready ConcurrencyConflict with nothing written; once released it is issued.
 */
final class RectificationRaceTest extends InvoiceTestCase
{
    private const CONFIG = ['series' => ['provider' => TestSeriesProvider::class]];

    public function testSecondRectificationIsCheckedUnderTheOriginalsLock(): void
    {
        [$alice, $bob, $original] = $this->twoPeople();
        $mine                     = $this->rectifying($alice, $original, -6_000);
        $theirs                   = $this->rectifying($bob, $original, -5_000);
        // Bob's first attempt fails at its flush (after the original's lock) and is rolled back.
        $failed = new class {
            public bool $done = false;

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityUpdates() as $entity) {
                    if (!$this->done && $entity instanceof Invoice && $entity->getRectifiesInvoiceId() !== null) {
                        $this->done = true;

                        throw new LockWaitTimeoutException(new class('Lock wait timeout exceeded', 'HY000', 1205) extends AbstractException {}, null);
                    }
                }
            }
        };
        $this->manager($bob)->getEventManager()->addEventListener(Events::onFlush, $failed);
        // Between bob's rollback and his replay, alice issues hers on her own connection.
        $issued     = null;
        $dispatcher = $this->dispatcher($bob);
        $dispatcher->addListener(WriteUnitRetryEvent::class, function () use ($alice, $mine, &$issued): void {
            $issued ??= $this->issueOn($alice, $mine)->number;
        });

        try {
            $this->issueOn($bob, $theirs);
            self::fail('The second rectifying invoice exceeds the original.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::RECTIFICATION_LIMIT, $e->inputCode);
        }

        self::assertTrue($failed->done);
        self::assertSame('R2026-00001', $issued);
        $reader = $this->service($alice, InvoiceReaderInterface::class);
        self::assertSame(Lifecycle::RectifiedPartially, $reader->get($original)->invoice->lifecycle);
        self::assertSame(12_100 - 7_260, $reader->get($original)->invoice->outstandingMinor);
        self::assertSame(Lifecycle::Draft, $reader->get($theirs)->invoice->lifecycle);
        self::assertCount(1, array_filter($this->state($alice)->audit, static fn (AuditEntry $e): bool => $e->action === 'invoice.rectified'));
        self::assertCount(0, array_filter($this->state($bob)->audit, static fn (AuditEntry $e): bool => $e->action === 'invoice.rectified'));
        // No number was consumed by bob's refusal.
        $small = $this->rectifying($bob, $original, -1_000);
        self::assertSame('R2026-00002', $this->issueOn($bob, $small)->number);
        self::assertSame(12_100 - 7_260 - 1_210, $reader->get($original)->invoice->outstandingMinor);
    }

    public function testAFullRectificationRacedByAnIncreaseIsRefusedUnderTheLock(): void
    {
        [$alice, $bob, $original] = $this->twoPeople();
        // Both drafts made while the original is untouched: bob's full one, alice's increase.
        $full     = $this->service($bob, RectificationServiceInterface::class)->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Full, RectificationCause::R1))->id;
        $increase = $this->rectifying($alice, $original, 1_000);
        $failed   = new class {
            public bool $done = false;

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityUpdates() as $entity) {
                    if (!$this->done && $entity instanceof Invoice && $entity->getRectifiesInvoiceId() !== null) {
                        $this->done = true;

                        throw new LockWaitTimeoutException(new class('Lock wait timeout exceeded', 'HY000', 1205) extends AbstractException {}, null);
                    }
                }
            }
        };
        $this->manager($bob)->getEventManager()->addEventListener(Events::onFlush, $failed);
        // Between bob's rollback and his replay, alice issues the increase.
        $issued = null;
        $this->dispatcher($bob)->addListener(WriteUnitRetryEvent::class, function () use ($alice, $increase, &$issued): void {
            $issued ??= $this->issueOn($alice, $increase)->number;
        });
        try {
            $this->issueOn($bob, $full);
            self::fail('The original was rectified meanwhile: a full one would leave it owed.');
        } catch (InvalidInputException $e) {
            self::assertSame(['kind' => 'error.rectification_full_partial'], $e->errors);
        }
        self::assertTrue($failed->done);
        self::assertSame('R2026-00001', $issued);
        $reader = $this->service($alice, InvoiceReaderInterface::class);
        self::assertSame(Lifecycle::RectifiedPartially, $reader->get($original)->invoice->lifecycle);
        self::assertSame(12_100 + 1_210, $reader->get($original)->invoice->outstandingMinor);
        self::assertSame(Lifecycle::Draft, $reader->get($full)->invoice->lifecycle);
    }

    public function testHeldOriginalRowAnswersConflictAndWritesNothing(): void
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
        $original = $this->draft();
        $this->issue($original);
        $this->st()->actor = 'bob';
        $draft             = $this->rectifying($this->c, $original, -2_000);
        $em                = $this->manager($this->c);
        $platform          = $em->getConnection()->getDatabasePlatform();
        self::assertTrue($platform instanceof AbstractMySQLPlatform || $platform instanceof PostgreSQLPlatform);
        if ($platform instanceof PostgreSQLPlatform) {
            $em->getConnection()->executeStatement("SET lock_timeout = '1s'");
        }
        $holder = DriverManager::getConnection($em->getConnection()->getParams());
        $holder->beginTransaction();
        $holder->fetchAllAssociative('SELECT id FROM nowo_invoice WHERE id = ? FOR UPDATE', [$original]);
        try {
            $this->issue($draft);
            self::fail('A lock conflict was expected.');
        } catch (ConcurrencyConflict $e) {
            self::assertFalse($e->committed);
        } finally {
            $holder->rollBack();
            $holder->close();
        }
        $reader = $this->reader();
        self::assertSame(Lifecycle::Draft, $reader->get($draft)->invoice->lifecycle);
        self::assertSame(Lifecycle::Issued, $reader->get($original)->invoice->lifecycle);
        self::assertSame('R2026-00001', $this->issue($draft)->number);
        self::assertSame(Lifecycle::RectifiedPartially, $reader->get($original)->invoice->lifecycle);
    }

    /**
     * Kernel A (alice, with the issued original of 121.00) and kernel B (bob) on its own connection.
     *
     * @return array{ContainerInterface, ContainerInterface, string}
     */
    private function twoPeople(): array
    {
        $alice   = $this->boot(self::CONFIG, Host::standard());
        $this->c = $alice;
        $this->issuer();
        $original = $this->draft();
        $this->issue($original);
        $bob                      = $this->boot(self::CONFIG, Host::standard(), [], false);
        $this->state($bob)->actor = 'bob';

        return [$alice, $bob, $original];
    }

    /**
     * A rectifying draft by differences of `$original` (one line of `$price` at 21 %) made on `$container`.
     */
    private function rectifying(ContainerInterface $container, string $original, int $price): string
    {
        return $this->service($container, RectificationServiceInterface::class)->createDraft(new InvoiceId($original), new RectificationInput(RectificationKind::Differences, RectificationCause::R1, null, [new DraftLineInput('Correction', 10_000, $price, 210_000)]))->id;
    }

    private function issueOn(ContainerInterface $container, string $id): IssueOutcome
    {
        $version = $this->service($container, InvoiceReaderInterface::class)->get($id)->invoice->version;

        return $this->service($container, InvoiceIssuerServiceInterface::class)->issue($id, $version, new IssueOptions());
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
