<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use RuntimeException;

/**
 * A permission the caller does not hold in the tenant (answered with `security.deny_status`, 404 by default, Q-IK-20;
 * API `ACCESS_002`).
 */
final class AccessDeniedException extends RuntimeException
{
    /**
     * Wires the missing permission.
     */
    public function __construct(public readonly ?InvoicePermission $permission = null)
    {
        parent::__construct('Access denied.');
    }
}
