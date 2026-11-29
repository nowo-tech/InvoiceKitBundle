<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The permission decisions of the current caller in a tenant (contract §15): the host maps the kit's permissions to its
 * own keys (for example `crm.invoices.view` / `.issue` / `.manage` and `crm.amounts.view`). Default: the configured
 * role lists (`security.*_roles`). Deny by default; asked per call.
 */
interface InvoiceAccessCheckerInterface
{
    /**
     * Whether the actor holds the permission in the tenant.
     */
    public function isGranted(InvoicePermission $permission, TenantRef $tenant, ActorRef $actor): bool;
}
