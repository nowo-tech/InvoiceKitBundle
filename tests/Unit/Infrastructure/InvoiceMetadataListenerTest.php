<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use LogicException;
use Nowo\InvoiceKitBundle\Domain\Model\StoredDocument;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\InvoiceMetadataListener;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\Type\UtcDateTimeType;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class InvoiceMetadataListenerTest extends TestCase
{
    /**
     * @param class-string $class
     *
     * @return ClassMetadata<object>
     */
    private function metadata(string $class = StoredDocument::class): ClassMetadata
    {
        $metadata = new ClassMetadata($class);
        $metadata->setPrimaryTable(['name' => 'invoice_document', 'indexes' => ['by_tenant' => ['columns' => ['tenant_id']], 0 => ['columns' => ['x']]]]);
        $metadata->mapField(['fieldName' => 'invoiceId', 'columnName' => 'invoice_id', 'type' => 'string', 'length' => 36, 'id' => true]);
        $metadata->mapField(['fieldName' => 'content', 'columnName' => 'content', 'type' => 'blob']);
        $metadata->mapField(['fieldName' => 'createdAt', 'columnName' => 'created_at', 'type' => UtcDateTimeType::NAME]);
        $metadata->mapField(['fieldName' => 'locale', 'columnName' => 'locale', 'type' => UtcDateTimeType::NAME, 'nullable' => true]);

        return $metadata;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function listen(ClassMetadata $metadata, ?AbstractPlatform $platform): void
    {
        $connection = $this->createStub(Connection::class);
        if (!$platform instanceof AbstractPlatform) {
            $connection->method('getDatabasePlatform')->willThrowException(new RuntimeException('down'));
        } else {
            $connection->method('getDatabasePlatform')->willReturn($platform);
        }
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        (new InvoiceMetadataListener('kit_'))->loadClassMetadata(new LoadClassMetadataEventArgs($metadata, $em));
    }

    public function testMariaDbAndPostgres(): void
    {
        $maria = $this->metadata();
        $this->listen($maria, new MariaDBPlatform());
        self::assertSame('kit_invoice_document', $maria->getTableName());
        self::assertArrayHasKey('kit_by_tenant', $maria->table['indexes'] ?? []);
        self::assertSame('LONGBLOB NOT NULL', $maria->fieldMappings['content']->columnDefinition);
        self::assertSame('DATETIME(6) NOT NULL', $maria->fieldMappings['createdAt']->columnDefinition);
        self::assertSame('DATETIME(6) DEFAULT NULL', $maria->fieldMappings['locale']->columnDefinition);
        self::assertSame('utf8mb4_nopad_bin', $maria->fieldMappings['invoiceId']->options['collation'] ?? null);

        $pg = $this->metadata();
        $this->listen($pg, new PostgreSQLPlatform());
        self::assertSame('TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL', $pg->fieldMappings['createdAt']->columnDefinition);
        self::assertNull($pg->fieldMappings['content']->columnDefinition);

        $sqlite = $this->metadata();
        $this->listen($sqlite, new SQLitePlatform());
        self::assertNull($sqlite->fieldMappings['createdAt']->columnDefinition);
    }

    public function testForeignClassesAndUnreachablePlatform(): void
    {
        $foreign = new ClassMetadata(stdClass::class);
        $foreign->setPrimaryTable(['name' => 'host']);
        $this->listen($foreign, new MariaDBPlatform());
        self::assertSame('host', $foreign->getTableName());

        $this->expectException(LogicException::class);
        $this->listen($this->metadata(), null);
    }
}
