<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The issuer data of a tenant (contract §5.1, Q-IK-4). Default: the kit's own storage (`<prefix>invoice_issuer`, the IBAN
 * sealed, edited on the kit's settings page); `issuer.provider` points it at a host service. The kit snapshots it at
 * issue either way.
 */
interface InvoiceIssuerProviderInterface
{
    /**
     * The tenant's issuer data; null = not configured (issuing refused with every field missing).
     */
    public function issuerOf(TenantRef $tenant): ?IssuerProfile;
}
