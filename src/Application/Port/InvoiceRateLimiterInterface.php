<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Port;

use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;

/**
 * The rate limits of `rate_limits.*` (send, preview, issue, pdf, api), keyed per tenant and actor (the API: per token).
 * Symfony RateLimiter in Infrastructure (or a host limiter service per bucket).
 */
interface InvoiceRateLimiterInterface
{
    /** Sending an invoice. */
    public const SEND = 'send';

    /** Rendering a draft preview. */
    public const PREVIEW = 'preview';

    /** Issuing. */
    public const ISSUE = 'issue';

    /** Downloading a stored PDF. */
    public const PDF = 'pdf';

    /** Any JSON API call. */
    public const API = 'api';

    /**
     * Takes one token of the bucket for the key.
     *
     * @throws RateLimitedException with the seconds to wait
     */
    public function consume(string $bucket, string $key): void;
}
