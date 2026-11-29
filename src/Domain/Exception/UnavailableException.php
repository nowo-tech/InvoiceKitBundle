<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use RuntimeException;
use Throwable;

/**
 * A collaborator the action needs is not installed or failed (503): sending without a mail sender or a failed hand-over
 * (`INV_009`).
 */
final class UnavailableException extends RuntimeException
{
    /** Sending unavailable. */
    public const SENDING = 'INV_009';

    /**
     * Wires the code.
     */
    public function __construct(public readonly string $unavailableCode = self::SENDING, ?Throwable $previous = null)
    {
        parent::__construct('Unavailable ' . $unavailableCode . '.', 0, $previous);
    }
}
