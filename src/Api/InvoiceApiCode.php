<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

/**
 * The API error codes (`^[A-Z][A-Z0-9]*_[0-9]{3}$`, contract §15); messages are static English without ids, names or
 * amounts.
 */
final class InvoiceApiCode
{
    /** Missing, out of reach, gate off, other tenant (404). */
    public const NOT_FOUND = 'ACCESS_001';

    /** The person lacks the permission (answered with `security.deny_status`). */
    public const DENIED = 'ACCESS_002';

    /** The token's grant does not cover the operation (403). */
    public const TOKEN = 'TOKEN_001';

    /** Invalid input (422, `details.errors`). */
    public const INPUT = 'INPUT_001';

    /** Missing `Idempotency-Key` on a POST (400). */
    public const IDEMPOTENCY_MISSING = 'IDEMP_001';

    /** The same key with another body (422). */
    public const IDEMPOTENCY_MISMATCH = 'IDEMP_002';

    /** Missing `If-Match` on a write of an existing invoice (412). */
    public const VERSION = 'VERSION_001';

    /** Not `application/json` on a write (415). */
    public const MEDIA_TYPE = 'INPUT_002';

    /** Unknown operation (404). */
    public const UNKNOWN = 'INPUT_003';

    /** Rate limited (429 + Retry-After). */
    public const RATE = 'RATE_001';

    /** Lock conflict, safe to retry (409 + Retry-After + X-Conflict-Code). */
    public const CONFLICT = 'CONFLICT_001';

    /** Lock conflict after part of the request committed (409, no Retry-After). */
    public const CONFLICT_COMMITTED = 'CONFLICT_002';
}
