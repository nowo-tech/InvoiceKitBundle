<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceActorDirectoryInterface;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The default actor directory: knows nobody (the pages show actor ids). Stateless.
 */
final readonly class NullActorDirectory implements InvoiceActorDirectoryInterface
{
    /**
     * {@inheritDoc}
     */
    public function profiles(TenantRef $tenant, array $ids): array
    {
        return [];
    }
}
