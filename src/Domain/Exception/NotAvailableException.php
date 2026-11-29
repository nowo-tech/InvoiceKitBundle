<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use RuntimeException;
use Throwable;

/**
 * Nothing to show (404, API `ACCESS_001`): no tenant, the feature gate off, no actor, a missing invoice or another
 * tenant's. Never says which.
 */
final class NotAvailableException extends RuntimeException
{
    /**
     * Wires the message.
     */
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('Not available.', 0, $previous);
    }
}
