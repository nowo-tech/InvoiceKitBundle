<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

/**
 * The operations layer (contract §15; `api.enabled`): the in-process door the host's agent tools call, and what the
 * JSON controllers wrap. Never throws for a domain outcome: every refusal is an {@see InvoiceApiResult} with its code.
 * Checks, in order: tenant out of reach, gate off, missing ⇒ 404 `ACCESS_001`; grant ⇒ 403 `TOKEN_001` (agent channel:
 * fiscal tools off unless `api.mcp.allow_fiscal`); person ⇒ `ACCESS_002` with `security.deny_status`; writes:
 * `Idempotency-Key` on POST (400 `IDEMP_001`; the same key with another body 422 `IDEMP_002`; a repeated key answers
 * the stored outcome for `api.idempotency_hours`), `If-Match` on versioned writes (412 `VERSION_001`); rate limit `rate_limits.api` per
 * token (429 `RATE_001`).
 */
interface InvoiceApiOperationsInterface
{
    /**
     * Runs one call.
     */
    public function run(InvoiceApiCall $call): InvoiceApiResult;
}
