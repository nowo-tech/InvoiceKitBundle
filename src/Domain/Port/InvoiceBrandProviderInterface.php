<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\InvoiceBrand;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The brand of a tenant's documents and e-mails (default: the kit's neutral brand; the issuer's logo, when set,
 * overrides the brand logo on the PDF).
 */
interface InvoiceBrandProviderInterface
{
    /**
     * The tenant's brand.
     */
    public function brandOf(TenantRef $tenant): InvoiceBrand;
}
