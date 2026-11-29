<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Fixtures;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The tenant of {@see TestState}.
 */
final readonly class TestTenantResolver implements InvoiceTenantResolverInterface
{
    public function __construct(private TestState $state)
    {
    }

    public function current(): ?TenantRef
    {
        return $this->state->tenant === null ? null : new TenantRef($this->state->tenant);
    }

    public function timeZoneOf(TenantRef $tenant): string
    {
        return $this->state->zone;
    }
}
