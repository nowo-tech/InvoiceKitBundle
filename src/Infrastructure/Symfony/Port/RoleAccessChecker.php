<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Throwable;

/**
 * The default access checker (contract §14): a permission is granted when the signed-in user holds any role of its list
 * (`security.access_roles` for view, `issue_roles`, `manage_roles`, `amounts_roles`). Every permission is granted with
 * `security.allow_unauthenticated` (dev / demo only); nothing without SecurityBundle otherwise. Stateless.
 *
 * It ignores the `ActorRef` it is given and asks the current request's security token: right for the pages and the
 * session API; a host whose tools act for another principal (a service token, an agent) configures
 * `security.access_checker` with a checker that resolves the given actor.
 */
final readonly class RoleAccessChecker implements InvoiceAccessCheckerInterface
{
    /**
     * @param array<string, list<string>> $roles permission value => roles
     */
    public function __construct(private array $roles, private ?AuthorizationCheckerInterface $authorization = null, private bool $allowUnauthenticated = false)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function isGranted(InvoicePermission $permission, TenantRef $tenant, ActorRef $actor): bool
    {
        if ($this->allowUnauthenticated) {
            return true;
        }
        if (!$this->authorization instanceof AuthorizationCheckerInterface) {
            return false;
        }
        foreach ($this->roles[$permission->value] ?? [] as $role) {
            try {
                if ($this->authorization->isGranted($role)) {
                    return true;
                }
            } catch (Throwable) {
                return false;
            }
        }

        return false;
    }
}
