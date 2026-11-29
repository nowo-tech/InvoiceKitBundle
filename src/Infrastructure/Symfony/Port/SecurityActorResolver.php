<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceActorResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The default actor resolver: the signed-in user's identifier (null without one), or `anonymous` with
 * `security.allow_unauthenticated` (dev / demo only). Read per call from the token storage. Stateless.
 */
final readonly class SecurityActorResolver implements InvoiceActorResolverInterface
{
    /** The actor of the unauthenticated dev / demo mode. */
    public const ANONYMOUS = 'anonymous';

    /**
     * Wires the token storage (null without SecurityBundle).
     */
    public function __construct(private ?TokenStorageInterface $tokens = null, private bool $allowUnauthenticated = false)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function current(): ?ActorRef
    {
        $id = $this->tokens?->getToken()?->getUserIdentifier();
        if ($id !== null && $id !== '' && TenantRef::isValid($id)) {
            return new ActorRef($id);
        }

        return $this->allowUnauthenticated ? new ActorRef(self::ANONYMOUS) : null;
    }
}
