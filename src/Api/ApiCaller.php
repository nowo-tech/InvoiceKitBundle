<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

use Closure;
use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Model\IdempotencyRecord;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\CallOrigin;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use RuntimeException;

/**
 * The caller of ONE API call (contract §15): the call's tenant and the principal's actor, the host's permission
 * decisions, the origin (channel and token, audited). With an `Idempotency-Key`, the end of the write unit that
 * produces the call's outcome stores it (`<prefix>invoice_idempotency`, in the same transaction, so a rolled-back unit
 * stores nothing): `$respond` turns a unit's result into the response to keep, or null for a unit that is not the last
 * one. With `$claim` (the send: a random nonce of this call), the first unit stores a pending row carrying the nonce
 * instead, so a concurrent call with the same key is refused before it can mail (the key's unique row, under the invoice
 * lock of that unit), and the last unit completes the row with the outcome. A replayed claim unit takes the key's row as
 * its own only when the nonce matches: a row another call claimed in between is refused before the mail (ZEV-v-L1).
 * Built per call, never kept in a service.
 *
 * @internal
 */
final class ApiCaller implements InvoiceCallerInterface
{
    private bool $stored = false;

    /** A pending row of the key was stored by a committed unit of this call. */
    private bool $claimed = false;

    /** The pending row was stored by the last unit that ran (checked again when the next unit begins). */
    private bool $claimedNow = false;

    /**
     * @param Closure(mixed): ?InvoiceApiResult|null $respond
     * @param string|null $claim the send's claim nonce (random per call), null for no claim
     */
    public function __construct(
        private readonly InvoiceApiCall $call,
        private readonly InvoiceAccessCheckerInterface $access,
        private readonly InvoiceStoreInterface $store,
        private readonly DateTimeImmutable $now,
        private readonly ?string $requestHash = null,
        private readonly ?Closure $respond = null,
        private readonly ?string $claim = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function tenant(): TenantRef
    {
        return $this->call->tenant;
    }

    /**
     * {@inheritDoc}
     */
    public function actor(): ActorRef
    {
        return $this->call->principal->actor;
    }

    /**
     * {@inheritDoc}
     */
    public function isGranted(InvoicePermission $permission, TenantRef $tenant, ActorRef $actor): bool
    {
        return $this->access->isGranted($permission, $tenant, $actor);
    }

    /**
     * {@inheritDoc}
     */
    public function origin(): CallOrigin
    {
        $principal = $this->call->principal;

        return new CallOrigin($principal->channel, $principal->tokenId, $principal->tokenName);
    }

    /**
     * {@inheritDoc}
     */
    public function beginUnit(): void
    {
        // A replayed attempt starts again: what the rolled-back attempt stored is gone.
        $this->stored = false; // @igor-ignore - per-call object, never a shared service
        if ($this->claimedNow && $this->claim !== null && $this->call->idempotencyKey !== null) {
            // The unit that stored the claim either committed (our row is there: the next unit completes it) or was
            // rolled back and is being replayed (no row: claim again). A row with another nonce is another call's
            // claim, stored in between: refused before the mail (the API answers it as a duplicate key).
            $record = $this->store->idempotency($this->call->tenant, $this->call->idempotencyKey, $this->call->operation->value);
            if ($record instanceof IdempotencyRecord && !$record->isClaimedBy($this->claim)) {
                throw new DuplicateRowException(new RuntimeException('Another call claimed the key.'));
            }
            $this->claimed = $record instanceof IdempotencyRecord; // @igor-ignore - per-call object, never a shared service
        }
        $this->claimedNow = false; // @igor-ignore - per-call object, never a shared service
    }

    /**
     * {@inheritDoc}
     */
    public function endUnit(mixed $result): void
    {
        if ($this->stored || $this->requestHash === null || $this->call->idempotencyKey === null || !$this->respond instanceof Closure) {
            return;
        }
        $key       = $this->call->idempotencyKey;
        $operation = $this->call->operation->value;
        if ($this->claim !== null && !$this->claimed) {
            $this->store->add(new IdempotencyRecord($this->call->tenant->value, $key, $operation, $this->requestHash, ['pending' => true, 'claim' => $this->claim], $this->now)); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
            $this->claimed    = true; // @igor-ignore - per-call object, never a shared service
            $this->claimedNow = true; // @igor-ignore - per-call object, never a shared service

            return;
        }
        $response = ($this->respond)($result);
        if (!$response instanceof InvoiceApiResult) {
            return;
        }
        $outcome = ['status' => $response->status, 'body' => $response->body, 'headers' => $response->headers];
        $claimed = $this->claimed ? $this->store->idempotency($this->call->tenant, $key, $operation) : null;
        if ($claimed instanceof IdempotencyRecord) {
            $claimed->complete($outcome);
        } else {
            $this->store->add(new IdempotencyRecord($this->call->tenant->value, $key, $operation, $this->requestHash, $outcome, $this->now)); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
        }
        $this->stored = true; // @igor-ignore - per-call object, never a shared service
    }
}
