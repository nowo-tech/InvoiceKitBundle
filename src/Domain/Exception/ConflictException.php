<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use Nowo\InvoiceKitBundle\Domain\Numbering\NumberFormat;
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

    /**
     * The rendered number is taken by another scope of the tenant (numbers are unique per tenant across document types
     * and series): two series formats overlap. The counter is rolled back, so the series keeps failing until the host
     * changes one of the formats ({@see NumberFormat::overlaps()});
     * audited `invoice.number_taken`, details `{reason: series_overlap, series}`.
     */
    public const NUMBER_TAKEN = 'INV_005';

    /** The issue date would be earlier than the latest issue of the series' counter (chronology guard). */
    public const CHRONOLOGY = 'INV_013';

    /** The stored PDF is not ready yet. */
    public const PDF_NOT_READY = 'INV_011';

    /** The settings or issuer changed since they were read. */
    public const SETTINGS_STALE = 'INV_012';

    /**
     * @param array<string, string> $details codes only (`reason`, `series`), never data
     */
    public function __construct(public readonly string $conflictCode, public readonly ?int $retryAfter = null, ?Throwable $previous = null, public readonly array $details = [])
    {
        parent::__construct('Conflict ' . $conflictCode . '.', 0, $previous);
    }
}
