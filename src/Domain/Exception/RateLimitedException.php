<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use RuntimeException;

/**
 * A rate limit of `rate_limits.*` refused the call (429 + `Retry-After`, API `RATE_001`): send, preview, issue, PDF,
 * API.
 */
final class RateLimitedException extends RuntimeException
{
    /** The API code. */
    public const CODE = 'RATE_001';

    /**
     * Wires the bucket and the wait.
     */
    public function __construct(public readonly string $bucket, public readonly int $retryAfter)
    {
        parent::__construct('Too many requests.');
    }
}
