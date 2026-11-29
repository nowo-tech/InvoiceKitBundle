<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;

/**
 * The id of an invoice (or of a line, a delivery): a canonical lower-case UUID string (the kit makes UUIDv7).
 */
final readonly class InvoiceId
{
    /** A canonical lower-case UUID. */
    public const PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D';

    /**
     * @throws InvalidArgumentException not a canonical lower-case UUID
     */
    public function __construct(public string $value)
    {
        if (!self::isValid($value)) {
            throw new InvalidArgumentException('An invoice id is a canonical lower-case UUID.');
        }
    }

    /**
     * Whether `$value` is a canonical lower-case UUID.
     */
    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }
}
