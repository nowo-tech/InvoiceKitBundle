<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The tenant of the current call (contract §5.1; default: the single tenant `default`). Asked on every call, never
 * cached across requests (worker mode).
 */
interface InvoiceTenantResolverInterface
{
    /**
     * The tenant of the current call; null answers 404 everywhere.
     */
    public function current(): ?TenantRef;

    /**
     * The tenant's IANA time zone (issue date, due dates); default the PHP default zone.
     */
    public function timeZoneOf(TenantRef $tenant): string;
}
