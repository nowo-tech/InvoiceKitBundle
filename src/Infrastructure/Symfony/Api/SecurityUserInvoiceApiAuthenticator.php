<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api;

use Nowo\InvoiceKitBundle\Api\InvoiceApiGrant;
use Nowo\InvoiceKitBundle\Api\InvoiceApiLevel;
use Nowo\InvoiceKitBundle\Api\InvoiceApiPrincipal;
use Nowo\InvoiceKitBundle\Api\InvoiceApiReach;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceActorResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Symfony\Component\HttpFoundation\Request;

/**
 * The default API authenticator: the signed-in person (the kit's actor resolver) in the request's tenant. A session has
 * no token, so the grant is the full one (level manage, every tick) and every tenant is in reach: the person's own
 * permissions are then checked by the operations layer, which answers a missing one with `security.deny_status`
 * (contract §14), never with the token answer 403 `TOKEN_001`. No tenant or no actor: null (404). Stateless.
 */
final readonly class SecurityUserInvoiceApiAuthenticator implements InvoiceApiAuthenticatorInterface
{
    /**
     * Wires the host ports.
     */
    public function __construct(private InvoiceActorResolverInterface $actors, private InvoiceTenantResolverInterface $tenants)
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

        return new InvoiceApiPrincipal($actor, new InvoiceApiGrant(InvoiceApiLevel::Manage, true, true, true), InvoiceApiReach::everything());
    }
}
