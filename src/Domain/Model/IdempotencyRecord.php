<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;

/**
 * A stored API write outcome (table `<prefix>invoice_idempotency`, REQ-RUNTIME-003 rule 7): per tenant, key and
 * operation, the request hash and the JSON response, kept `api.idempotency_hours` (default 24, 1 to 168; the purge
 * command deletes older rows).
 */
class IdempotencyRecord
{
    /**
     * Wires the row.
     *
     * @param array<string, mixed> $response
     */
    public function __construct(
        private string $tenantId,
        private string $idemKey,
        private string $operation,
        private string $requestHash,
        private array $response,
        private DateTimeImmutable $createdAt,
    ) {
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The key. */
    public function getIdemKey(): string
    {
        return $this->idemKey;
    }

    /** The operation. */
    public function getOperation(): string
    {
        return $this->operation;
    }

    /** The request hash. */
    public function getRequestHash(): string
    {
        return $this->requestHash;
    }

    /**
     * The stored response.
     *
     * @return array<string, mixed>
     */
    public function getResponse(): array
    {
        return $this->response;
    }

    /**
     * Whether the row only claims the key (a send between its units: the mail is leaving, the outcome is not stored yet).
     */
    public function isPending(): bool
    {
        return ($this->response['pending'] ?? false) === true;
    }

    /**
     * Whether the row is a pending claim stored by the call with this nonce (a send's replayed unit adopts only its own
     * claim, never another call's).
     */
    public function isClaimedBy(string $claim): bool
    {
        return $this->isPending() && ($this->response['claim'] ?? null) === $claim;
    }

    /**
     * Stores the outcome of a claimed key.
     *
     * @param array<string, mixed> $response
     */
    public function complete(array $response): void
    {
        $this->response = $response;
    }

    /** When it was stored. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
