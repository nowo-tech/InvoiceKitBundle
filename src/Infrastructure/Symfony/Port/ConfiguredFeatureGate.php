<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceFeatureGateInterface;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The default feature gate: `feature.default_enabled` for every tenant (false by default, FR-001). Stateless.
 */
final readonly class ConfiguredFeatureGate implements InvoiceFeatureGateInterface
{
    /**
     * Wires the switch.
     */
    public function __construct(private bool $enabled = false)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function isEnabled(TenantRef $tenant): bool
    {
        return $this->enabled;
    }
}
