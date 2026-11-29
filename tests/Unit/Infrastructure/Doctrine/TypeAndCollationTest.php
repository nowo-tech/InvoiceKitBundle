<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Infrastructure\Doctrine;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\BinaryCollation;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\Type\UtcDateTimeType;
use PHPUnit\Framework\TestCase;

final class TypeAndCollationTest extends TestCase
{
    public function testUtcType(): void
    {
        $type     = new UtcDateTimeType();
        $platform = new SQLitePlatform();
        self::assertSame(UtcDateTimeType::NAME, $type->getName());
        self::assertSame('2026-11-29 09:00:00.123000', $type->convertToDatabaseValue(new DateTimeImmutable('2026-11-29 10:00:00.123', new DateTimeZone('Europe/Madrid')), $platform));
        self::assertNull($type->convertToDatabaseValue(null, $platform));
        self::assertNull($type->convertToPHPValue(null, $platform));
        self::assertSame('UTC', $type->convertToPHPValue(new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid')), $platform)?->getTimezone()->getName());
        self::assertSame('2026-11-29 09:00:00.123000', $type->convertToPHPValue('2026-11-29 09:00:00.123', $platform)?->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-11-29 09:00:00', $type->convertToPHPValue('2026-11-29 09:00:00', $platform)?->format('Y-m-d H:i:s'));
        self::assertSame('2026-11-29', $type->convertToPHPValue('2026-11-29T09:00:00Z', $platform)?->format('Y-m-d'));
        self::assertInstanceOf(DateTimeImmutable::class, $type->convertToPHPValue(42, $platform));
    }

    public function testCollation(): void
    {
        self::assertSame(BinaryCollation::MARIADB, BinaryCollation::for(new MariaDBPlatform()));
        self::assertSame(BinaryCollation::MYSQL_8, BinaryCollation::for(new MySQL80Platform()));
        self::assertSame(BinaryCollation::FALLBACK, BinaryCollation::for(new MySQLPlatform()));
        self::assertNull(BinaryCollation::for(new PostgreSQLPlatform()));
    }
}
