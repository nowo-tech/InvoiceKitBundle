<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function hash;
use function hash_equals;
use function preg_match;

/**
 * A SHA-256 digest, lower-case hexadecimal (64 characters).
 */
final readonly class DocumentHash
{
    /**
     * @throws InvalidArgumentException not 64 lower-case hexadecimal characters
     */
    public function __construct(public string $value)
    {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $value) !== 1) {
            throw new InvalidArgumentException('A document hash is 64 lower-case hexadecimal characters.');
        }
    }

    /**
     * The hash of some bytes.
     */
    public static function of(string $bytes): self
    {
        return new self(hash('sha256', $bytes));
    }

    /**
     * Whether `$bytes` hash to this value (constant time).
     */
    public function matches(string $bytes): bool
    {
        return hash_equals($this->value, hash('sha256', $bytes));
    }
}
