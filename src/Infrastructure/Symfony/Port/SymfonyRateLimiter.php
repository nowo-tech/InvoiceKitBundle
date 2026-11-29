<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Application\Port\InvoiceRateLimiterInterface;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function hash;
use function max;
use function time;

/**
 * {@see InvoiceRateLimiterInterface} on Symfony RateLimiter: one factory per bucket (the kit's sliding window on the
 * host's cache, or a host factory of `rate_limits.<bucket>.limiter`); a bucket without a factory is unlimited. The key
 * is hashed (no tenant or actor id in the storage keys). Stateless.
 */
final readonly class SymfonyRateLimiter implements InvoiceRateLimiterInterface
{
    /**
     * @param array<string, RateLimiterFactoryInterface> $factories bucket => factory
     */
    public function __construct(private array $factories)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function consume(string $bucket, string $key): void
    {
        $factory = $this->factories[$bucket] ?? null;
        if ($factory === null) {
            return;
        }
        $limit = $factory->create(hash('sha256', $key))->consume();
        if (!$limit->isAccepted()) {
            throw new RateLimitedException($bucket, max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
    }
}
