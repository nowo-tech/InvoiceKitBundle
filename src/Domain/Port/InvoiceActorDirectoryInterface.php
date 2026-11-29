<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\ActorProfile;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * Display names of actors on the kit's pages (who created / issued). Default: none (the pages show the id).
 */
interface InvoiceActorDirectoryInterface
{
    /**
     * The profiles of the ids the host knows, keyed by id.
     *
     * @param list<string> $ids
     *
     * @return array<string, ActorProfile>
     */
    public function profiles(TenantRef $tenant, array $ids): array;
}
