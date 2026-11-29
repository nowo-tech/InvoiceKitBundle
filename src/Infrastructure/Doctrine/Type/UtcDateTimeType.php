<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Doctrine\Type;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeImmutableType;

use function is_string;

/**
 * Every instant of the kit is stored and read as **UTC to the microsecond**, whatever PHP's `date.timezone` is: the
 * column is `DATETIME(6)` on MySQL / MariaDB and `TIMESTAMP(6) WITHOUT TIME ZONE` on PostgreSQL (declared by the
 * metadata listener as the column definition, so schema comparisons stay quiet); SQLite keeps the text.
 */
final class UtcDateTimeType extends DateTimeImmutableType
{
    /** Type name used by the mapping. */
    public const NAME = 'nowo_invoice_utc_datetime';

    /** Format of the stored value. */
    public const FORMAT = 'Y-m-d H:i:s.u';

    /**
     * The UTC wall clock of the instant, with microseconds.
     *
     * @param T $value
     *
     * @return (T is null ? null : string)
     *
     * @template T
     */
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
        }

        return parent::convertToDatabaseValue($value, $platform);
    }

    /**
     * The stored UTC wall clock as a UTC instant (with or without a fraction).
     *
     * @param T $value
     *
     * @return (T is null ? null : DateTimeImmutable)
     *
     * @template T
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTimeImmutable
    {
        if ($value === null || $value instanceof DateTimeImmutable) {
            return $value?->setTimezone(new DateTimeZone('UTC'));
        }
        $utc  = new DateTimeZone('UTC');
        $text = is_string($value) ? $value : '';
        foreach (['!' . self::FORMAT, '!Y-m-d H:i:s'] as $format) {
            $read = DateTimeImmutable::createFromFormat($format, $text, $utc);
            if ($read !== false) {
                return $read;
            }
        }

        return new DateTimeImmutable($text, $utc);
    }

    /**
     * The type name (DBAL 3).
     */
    public function getName(): string
    {
        return self::NAME;
    }
}
