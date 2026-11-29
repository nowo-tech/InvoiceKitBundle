<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;
use function strlen;

/**
 * An opaque tenant id of the host (contract §4): 1 to 128 bytes of UTF-8, no control or format characters, no
 * whitespace at either end, never trimmed or folded, compared with `===` (REQ-SEC-006).
 */
final readonly class TenantRef
{
    /** The single tenant of a host without tenants. */
    public const DEFAULT = 'default';

    /**
     * @throws InvalidArgumentException a malformed id
     */
    public function __construct(public string $value)
    {
        if (!self::isValid($value)) {
            throw new InvalidArgumentException('A tenant id is 1 to 128 bytes of UTF-8 without control characters or edge whitespace.');
        }
    }

    /**
     * The single tenant of a host without tenants.
     */
    public static function default(): self
    {
        return new self(self::DEFAULT);
    }

    /**
     * Whether `$value` is a valid opaque id (the rule of every host id: tenants, actors, references).
     */
    public static function isValid(string $value): bool
    {
        return $value !== '' && strlen($value) <= 128 && preg_match('//u', $value) === 1
            && preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $value) !== 1
            && preg_match('/\A\s|\s\z/u', $value) !== 1;
    }

    /**
     * Whether both refer to the same tenant (byte for byte).
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
