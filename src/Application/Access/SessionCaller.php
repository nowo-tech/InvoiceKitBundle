<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Access;

use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceActorResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\CallOrigin;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The caller of the pages and the public services: the host's tenant resolver, actor resolver and access checker,
 * asked on every call. Stateless.
 */
final readonly class SessionCaller implements InvoiceCallerInterface
{
    /**
     * Wires the host ports.
     */
    public function __construct(private InvoiceTenantResolverInterface $tenants, private InvoiceActorResolverInterface $actors, private InvoiceAccessCheckerInterface $access, private string $channel = 'web')
    {
    }

    /**
     * {@inheritDoc}
     */
    public function tenant(): ?TenantRef
    {
        return $this->tenants->current();
    }

    /**
     * {@inheritDoc}
     */
    public function actor(): ?ActorRef
    {
        return $this->actors->current();
    }

    /**
     * {@inheritDoc}
     */
    public function isGranted(InvoicePermission $permission, TenantRef $tenant, ActorRef $actor): bool
    {
        return $this->access->isGranted($permission, $tenant, $actor);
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
