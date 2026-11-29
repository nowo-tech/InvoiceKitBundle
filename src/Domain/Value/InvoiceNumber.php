<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;

/**
 * An allocated invoice number: the rendered number (≤ 60 of `A-Za-z0-9/._-`), the series key, the period key (the
 * counter's scope, the format rendered with `#` for the counter) and the counter value.
 */
final readonly class InvoiceNumber
{
    /**
     * @throws InvalidArgumentException a malformed number or a value below 1
     */
    public function __construct(public string $value, public string $seriesKey, public string $periodKey, public int $sequence)
    {
        if (!self::isValid($value) || $sequence < 1 || preg_match('/\A[A-Za-z0-9\/._#-]{1,64}\z/D', $periodKey) !== 1) {
            throw new InvalidArgumentException('An invoice number is 1 to 60 characters of A-Z, a-z, 0-9, "/", ".", "_" or "-" with a counter of at least 1.');
        }
    }

    /**
     * Whether `$value` is a valid rendered number.
     */
    public static function isValid(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9\/._-]{1,60}\z/D', $value) === 1;
    }
}
