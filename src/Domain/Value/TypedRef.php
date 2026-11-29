<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function explode;
use function preg_match;
use function str_contains;

/**
 * Shared rules of {@see CustomerRef} and {@see SourceRef}: a type (`^[a-z][a-z0-9_.-]{0,63}$`) and an opaque id (the
 * rules of {@see TenantRef}), written `type:id`.
 *
 * @internal
 */
final class TypedRef
{
    /** A type. */
    public const TYPE_PATTERN = '/\A[a-z][a-z0-9_.-]{0,63}\z/D';

    /**
     * Checks a type and an id.
     *
     * @throws InvalidArgumentException
     */
    public static function check(string $type, string $id): void
    {
        if (preg_match(self::TYPE_PATTERN, $type) !== 1 || !TenantRef::isValid($id)) {
            throw new InvalidArgumentException('A reference is a type (a-z, 0-9, "_", ".", "-", letter first, at most 64) and an opaque id.');
        }
    }

    /**
     * The type and id of `type:id`.
     *
     * @throws InvalidArgumentException
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $value): array
    {
        if (!str_contains($value, ':')) {
            throw new InvalidArgumentException('A reference is written type:id.');
        }
        [$type, $id] = explode(':', $value, 2);
        self::check($type, $id);

        return [$type, $id];
    }
}
