<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use RuntimeException;
use Throwable;

/**
 * A domain conflict (409 with its own body code and no `X-Conflict-Code`): a stale version, an action the state does
 * not allow, a number taken by another scope, a document not stored yet (with `Retry-After`), stale settings.
 */
final class ConflictException extends RuntimeException
{
    /** The invoice changed since it was read (`invoice_stale`). */
    public const STALE = 'INV_001';

    /** Not allowed in this state (`not a draft`, already issued). */
    public const STATE = 'INV_002';

    /** The rendered number is taken by another scope (`invoice_number_taken`). */
    public const NUMBER_TAKEN = 'INV_005';

    /** The stored PDF is not ready yet. */
    public const PDF_NOT_READY = 'INV_011';

    /** The settings or issuer changed since they were read. */
    public const SETTINGS_STALE = 'INV_012';

    /**
     * Wires the code.
     */
    public function __construct(public readonly string $conflictCode, public readonly ?int $retryAfter = null, ?Throwable $previous = null)
    {
        parent::__construct('Conflict ' . $conflictCode . '.', 0, $previous);
    }
}
