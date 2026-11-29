<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The tenant, actor, "now", the tenant's zone and the caller of one call, resolved by {@see InvoiceAccess}. Never kept
 * between calls.
 */
final readonly class InvoiceContext
{
    /**
     * Wires the call's context.
     */
    public function __construct(public TenantRef $tenant, public ActorRef $actor, public DateTimeImmutable $now, public string $zone, public InvoiceCallerInterface $caller)
    {
    }

    /**
     * Today in the tenant's zone.
     */
    public function today(): DateImmutable
    {
        return DateImmutable::of($this->now, $this->zone);
    }

    /**
     * The channel of the call (`web`, `api`, `mcp`, `console`).
     */
    public function channel(): string
    {
        return $this->caller->origin()->channel;
    }
}
