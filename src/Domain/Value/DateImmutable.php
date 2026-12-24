<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

use function preg_match;

/**
 * A calendar date (`Y-m-d`) without time or zone (issue, operation and due dates in the tenant's zone).
 */
final readonly class DateImmutable
{
    /**
     * @throws InvalidArgumentException not a real `Y-m-d` date
     */
    public function __construct(public string $value)
    {
        $parsed = preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC')) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('A date is a real Y-m-d date.');
        }
    }

    /**
     * The date of an instant in a time zone.
     */
    public static function of(DateTimeImmutable $instant, ?string $zone = null): self
    {
        return new self(($zone === null ? $instant : $instant->setTimezone(new DateTimeZone($zone)))->format('Y-m-d'));
    }

    /**
     * Midnight UTC of the date (for DATE columns).
     */
    public function toDateTime(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->value . ' 00:00:00', new DateTimeZone('UTC'));
    }

    /**
     * The date `$days` later (or earlier when negative).
     */
    public function plusDays(int $days): self
    {
        return new self($this->toDateTime()->modify(($days < 0 ? '' : '+') . $days . ' days')->format('Y-m-d'));
    }

    /**
     * The number of days from this date to `$other` (negative when `$other` is earlier).
     */
    public function daysTo(self $other): int
    {
        $days = (int) $this->toDateTime()->diff($other->toDateTime())->days;

        return $other->value < $this->value ? -$days : $days;
    }

    /**
     * Negative, zero or positive as this date is before, equal to or after `$other`.
     */
    public function compare(self $other): int
    {
        return $this->value <=> $other->value;
    }
}
