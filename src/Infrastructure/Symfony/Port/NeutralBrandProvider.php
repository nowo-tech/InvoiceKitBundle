<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceBrandProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceBrand;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The default brand provider: the kit's neutral brand for every tenant. Stateless.
 */
final readonly class NeutralBrandProvider implements InvoiceBrandProviderInterface
{
    /**
     * {@inheritDoc}
     */
    public function brandOf(TenantRef $tenant): InvoiceBrand
    {
        return InvoiceBrand::neutral();
    }
}
