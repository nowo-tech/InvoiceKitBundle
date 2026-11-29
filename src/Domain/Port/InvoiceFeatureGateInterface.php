<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * Whether invoicing is on for a tenant (FR-001; default `feature.default_enabled`, false). Off: every route and
 * operation answers 404 and nothing is rendered.
 */
interface InvoiceFeatureGateInterface
{
    /**
     * Whether invoicing is enabled for the tenant.
     */
    public function isEnabled(TenantRef $tenant): bool;
}
