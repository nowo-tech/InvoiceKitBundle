<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api;

use Nowo\InvoiceKitBundle\Api\InvoiceApiGrant;
use Nowo\InvoiceKitBundle\Api\InvoiceApiLevel;
use Nowo\InvoiceKitBundle\Api\InvoiceApiPrincipal;
use Nowo\InvoiceKitBundle\Api\InvoiceApiReach;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceActorResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Symfony\Component\HttpFoundation\Request;

/**
 * The default API authenticator: the signed-in person (the kit's actor resolver) in the request's tenant, with a grant
 * from the access checker (level manage / issue / view, the amounts tick with `amounts_view`, destructive and fiscal
 * with `issue`), every tenant in reach. No tenant, no actor or no view permission: null (404). Stateless.
 */
final readonly class SecurityUserInvoiceApiAuthenticator implements InvoiceApiAuthenticatorInterface
{
    /**
     * Wires the host ports.
     */
    public function __construct(private InvoiceActorResolverInterface $actors, private InvoiceTenantResolverInterface $tenants, private InvoiceAccessCheckerInterface $access)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function authenticate(Request $request): ?InvoiceApiPrincipal
    {
        $actor  = $this->actors->current();
        $tenant = $this->tenants->current();
        if (!$actor instanceof ActorRef || !$tenant instanceof TenantRef) {
            return null;
        }
        $can   = fn (InvoicePermission $p): bool => $this->access->isGranted($p, $tenant, $actor);
        $issue = $can(InvoicePermission::Issue);
        $level = match (true) {
            $can(InvoicePermission::Manage) => InvoiceApiLevel::Manage,
            $issue                          => InvoiceApiLevel::Issue,
            $can(InvoicePermission::View)   => InvoiceApiLevel::View,
            default                         => null,
        };

        return $level === null ? null : new InvoiceApiPrincipal($actor, new InvoiceApiGrant($level, $can(InvoicePermission::AmountsView), $issue, $issue), InvoiceApiReach::everything());
    }
}
