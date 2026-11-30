<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

use function preg_match;

/**
 * The real duplicate-key message of MySQL / MariaDB under each `lc_messages` (audit ZFA-I1): a number collision is
 * recognised whatever the words of the server's language, and a duplicate idempotency key never is.
 */
final class DuplicateKeyLocaleTest extends InvoiceTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (['en_US', 'es_ES', 'de_DE', 'fr_FR', 'cs_CZ', 'sk_SK', 'hu_HU', 'ja_JP', 'ru_RU', 'ko_KR'] as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testARealNumberCollisionIsRecognisedInEveryLanguage(string $locale): void
    {
        $this->kit();
        $this->issuer();
        $id = $this->draft();
        $this->issue($id);
        $connection = $this->connection();
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('MySQL / MariaDB message languages.');
        }
        try {
            $connection->executeStatement("SET SESSION lc_messages = '" . $locale . "'");
        } catch (Throwable) {
            self::markTestSkipped('The server has no ' . $locale . ' messages.');
        }
        // A copy of the issued row under a new id: only its number and sequence keys refuse it.
        $connection->executeStatement('CREATE TEMPORARY TABLE nowo_invoice_copy AS SELECT * FROM nowo_invoice');
        $connection->executeStatement("UPDATE nowo_invoice_copy SET id = '00000000-0000-7000-8000-0000000000aa'");
        try {
            $connection->executeStatement('INSERT INTO nowo_invoice SELECT * FROM nowo_invoice_copy');
            self::fail('A duplicate was expected.');
        } catch (Throwable $e) {
            self::assertTrue((new DuplicateRowException($e))->numberKey, $locale . ': ' . $e->getMessage());
        } finally {
            $connection->executeStatement('DROP TEMPORARY TABLE nowo_invoice_copy');
            $connection->executeStatement("SET SESSION lc_messages = 'en_US'");
        }
    }

    public function testMariaDbSwahiliMessageIsNeverANumberKey(): void
    {
        // Audit ZFG-I4: `sw_KE` is accepted by MariaDB 11.4 (not by MySQL, which skips here) and its duplicate-key message
        // is broken: an unfilled placeholder and the value in the key slot. The real message must fail safe.
        $this->kit();
        $this->issuer();
        $id = $this->draft();
        $this->issue($id);
        $connection = $this->connection();
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('MySQL / MariaDB message languages.');
        }
        try {
            $connection->executeStatement("SET SESSION lc_messages = 'sw_KE'");
        } catch (Throwable) {
            self::markTestSkipped('The server has no sw_KE messages (MySQL).');
        }
        $connection->executeStatement('CREATE TEMPORARY TABLE nowo_invoice_copy AS SELECT * FROM nowo_invoice');
        $connection->executeStatement("UPDATE nowo_invoice_copy SET id = '00000000-0000-7000-8000-0000000000aa'");
        try {
            $connection->executeStatement('INSERT INTO nowo_invoice SELECT * FROM nowo_invoice_copy');
            self::fail('A duplicate was expected.');
        } catch (Throwable $e) {
            if (preg_match('/%[- +#0]*\d*(?:\.\d+)?[sTd]/', $e->getMessage()) !== 1) {
                self::markTestSkipped('This server fills the sw_KE placeholder: ' . $e->getMessage());
            }
            // A real number collision, reported as a conflict (never as a duplicate number): fail-safe, documented.
            self::assertFalse((new DuplicateRowException($e))->numberKey, $e->getMessage());
        } finally {
            $connection->executeStatement('DROP TEMPORARY TABLE nowo_invoice_copy');
            $connection->executeStatement("SET SESSION lc_messages = 'en_US'");
        }
    }

    #[DataProvider('locales')]
    public function testADuplicateIdempotencyKeyIsNeverANumberKey(string $locale): void
    {
        $this->kit();
        $connection = $this->connection();
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('MySQL / MariaDB message languages.');
        }
        try {
            $connection->executeStatement("SET SESSION lc_messages = '" . $locale . "'");
        } catch (Throwable) {
            self::markTestSkipped('The server has no ' . $locale . ' messages.');
        }
        // The caller-chosen key imitates the number key's name.
        $insert = "INSERT INTO nowo_invoice_idempotency (tenant_id, idem_key, operation, request_hash, response, created_at) VALUES ('default', 'nowo_invoice_number_uniq', 'invoice.issue', 'h', '{}', '2026-01-01 00:00:00')";
        try {
            $connection->executeStatement($insert);
            $connection->executeStatement($insert);
            self::fail('A duplicate was expected.');
        } catch (Throwable $e) {
            self::assertFalse((new DuplicateRowException($e))->numberKey, $locale . ': ' . $e->getMessage());
        } finally {
            $connection->executeStatement("SET SESSION lc_messages = 'en_US'");
        }
    }

    private function connection(): Connection
    {
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em->getConnection();
    }
}
