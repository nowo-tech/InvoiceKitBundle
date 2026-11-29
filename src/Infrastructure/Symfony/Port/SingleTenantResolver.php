<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

use function date_default_timezone_get;

/**
 * The default tenant resolver: one tenant `default` in PHP's default time zone. Stateless.
 */
final readonly class SingleTenantResolver implements InvoiceTenantResolverInterface
{
    /**
     * {@inheritDoc}
     */
    public function current(): TenantRef
    {
        return TenantRef::default();
    }

    /**
     * {@inheritDoc}
     */
    public function timeZoneOf(TenantRef $tenant): string
    {
        return date_default_timezone_get();
    }
}
