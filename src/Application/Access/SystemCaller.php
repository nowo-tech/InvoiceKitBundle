<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Access;

use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\CallOrigin;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The caller of a call the host makes without a request or a signed-in person (block D): the reminder sweep of its
 * scheduler and its payment webhook. The tenant is explicit, the actor is the system actor the host names in
 * configuration (`payments.system_actor`), every permission is held (the host decided to make the call) and the
 * feature gate still applies. Built per call, never kept in a service.
 */
final readonly class SystemCaller implements InvoiceCallerInterface
{
    /**
     * Wires the call's tenant, the system actor and the channel (`system`).
     */
    public function __construct(private TenantRef $tenant, private ActorRef $actor, private string $channel = 'system')
    {
    }

    /**
     * {@inheritDoc}
     */
    public function tenant(): TenantRef
    {
        return $this->tenant;
    }

    /**
     * {@inheritDoc}
     */
    public function actor(): ActorRef
    {
        return $this->actor;
    }

    /**
     * {@inheritDoc}
     */
    public function isGranted(InvoicePermission $permission, TenantRef $tenant, ActorRef $actor): bool
    {
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function origin(): CallOrigin
    {
        return new CallOrigin($this->channel);
    }

    /**
     * {@inheritDoc}
     */
    public function beginUnit(): void
    {
    }

    /**
     * {@inheritDoc}
     */
    public function endUnit(mixed $result): void
    {
    }
}
