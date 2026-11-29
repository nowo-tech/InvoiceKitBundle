<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Access;

use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\CallOrigin;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * Who is calling, for ONE call: the tenant, the actor, the permission decisions and the origin. {@see SessionCaller}
 * serves the pages and the public services; an API principal gets its own caller. Built per call and passed down,
 * never stored in a service (worker mode).
 */
interface InvoiceCallerInterface
{
    /** The tenant of the call; null answers 404. */
    public function tenant(): ?TenantRef;

    /** The acting person; null answers 404. */
    public function actor(): ?ActorRef;

    /** Whether the permission is held in the tenant. */
    public function isGranted(InvoicePermission $permission, TenantRef $tenant, ActorRef $actor): bool;

    /** Where the call came from. */
    public function origin(): CallOrigin;

    /** Runs first inside every write unit of the call (the API's idempotency claim); may throw to refuse. */
    public function beginUnit(): void;

    /** Runs last inside every write unit of the call, with the unit's result (the API stores the outcome). */
    public function endUnit(mixed $result): void;
}
