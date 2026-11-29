<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use DateTimeZone;
use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceFeatureGateInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Psr\Clock\ClockInterface;
use Throwable;

use function date_default_timezone_get;

/**
 * Resolves every call (contract §6, §14): tenant → feature gate → actor → permissions, per call. A missing tenant, a
 * gate that is off or no actor answers 404 ({@see NotAvailableException}); a missing permission
 * {@see AccessDeniedException} (answered with `security.deny_status`). Stateless.
 */
final readonly class InvoiceAccess
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private InvoiceCallerInterface $caller, private InvoiceFeatureGateInterface $gate, private InvoiceTenantResolverInterface $tenants, private ClockInterface $clock)
    {
    }

    /**
     * A copy for another caller (an API principal), for one call.
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($caller, $this->gate, $this->tenants, $this->clock);
    }

    /**
     * The context of the call holding every permission given.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function context(InvoicePermission ...$permissions): InvoiceContext
    {
        $tenant = $this->caller->tenant();
        if (!$tenant instanceof TenantRef || !$this->gate->isEnabled($tenant)) {
            throw new NotAvailableException();
        }
        $actor = $this->caller->actor();
        if (!$actor instanceof ActorRef) {
            throw new NotAvailableException();
        }
        foreach ($permissions as $permission) {
            if (!$this->caller->isGranted($permission, $tenant, $actor)) {
                throw new AccessDeniedException($permission);
            }
        }

        return new InvoiceContext($tenant, $actor, $this->clock->now()->setTimezone(new DateTimeZone('UTC')), $this->zone($tenant), $this->caller);
    }

    /**
     * Whether the caller holds a permission (for buttons; never instead of the service's own check).
     */
    public function can(InvoicePermission ...$permissions): bool
    {
        try {
            $this->context(...$permissions);

            return true;
        } catch (NotAvailableException|AccessDeniedException) {
            return false;
        }
    }

    /**
     * The tenant's zone (the PHP default when the host answers an unknown zone).
     */
    public function zone(TenantRef $tenant): string
    {
        $zone = $this->tenants->timeZoneOf($tenant);
        try {
            new DateTimeZone($zone);

            return $zone;
        } catch (Throwable) {
            return date_default_timezone_get();
        }
    }
}
