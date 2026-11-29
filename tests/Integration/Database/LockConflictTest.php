<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestSeriesProvider;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\TransactionContract\ConcurrencyConflict;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function str_starts_with;

/**
 * The issue under a lock held by another connection (contract §10, REQ-RUNTIME-003): the sequence row is taken
 * `FOR UPDATE` by a second connection, the issue unit waits, is replayed, and ends in a 409-ready ConcurrencyConflict
 * with nothing written (the draft stays a draft, the number is not consumed). MySQL / MariaDB only (a one-second lock
 * wait on every connection of the kit through the init command; SQLite has no row locks).
 */
final class LockConflictTest extends InvoiceTestCase
{
    public function testHeldSequenceRowAnswersConflictAndLeavesTheDraft(): void
    {
        if (!str_starts_with(TestKernel::defaultDatabaseUrl(), 'mysql')) {
            self::markTestSkipped('Row locks with a short lock wait need MySQL / MariaDB.');
        }
        $host = static function (ContainerConfigurator $container, string $url): void {
            $container->extension('doctrine', [
                'dbal' => ['url' => $url, 'options' => [1002 => 'SET SESSION innodb_lock_wait_timeout = 1']],
                'orm'  => ['entity_managers' => ['default' => ['connection' => 'default'], 'nowo_invoice_kit' => ['connection' => 'default']]],
            ]);
        };
        $this->c = $this->boot(['series' => ['provider' => TestSeriesProvider::class]], $host);
        $this->issuer();
        $this->issue($this->draft());
        $draft = $this->draft();
        $em    = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertInstanceOf(AbstractMySQLPlatform::class, $em->getConnection()->getDatabasePlatform());
        $holder = DriverManager::getConnection($em->getConnection()->getParams());
        $holder->beginTransaction();
        $holder->fetchAllAssociative('SELECT next_value FROM nowo_invoice_sequence FOR UPDATE');
        try {
            $this->issue($draft);
            self::fail('A lock conflict was expected.');
        } catch (ConcurrencyConflict $e) {
            self::assertFalse($e->committed);
        } finally {
            $holder->rollBack();
            $holder->close();
        }
        self::assertSame(Lifecycle::Draft, $this->reader()->get($draft)->invoice->lifecycle);
        self::assertSame('F2026-00002', $this->issue($draft)->number);
    }
}
