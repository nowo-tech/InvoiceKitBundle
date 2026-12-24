<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceViesCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ViesResult;
use Psr\Clock\ClockInterface;

/**
 * The default VIES checker (`tax.vies_checker: null`): no VIES client, every check is `unavailable`, so an intra-EU
 * business customer is invoiced with domestic VAT unless the issue confirms the reverse charge. Stateless.
 */
final readonly class NullViesChecker implements InvoiceViesCheckerInterface
{
    /**
     * Wires the clock.
     */
    public function __construct(private ClockInterface $clock)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function check(string $country, string $vatNumber): ViesResult
    {
        return ViesResult::unavailable($this->clock->now());
    }
}
