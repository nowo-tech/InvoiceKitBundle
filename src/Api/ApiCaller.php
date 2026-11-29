<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

use Closure;
use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Model\IdempotencyRecord;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\CallOrigin;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The caller of ONE API call (contract §15): the call's tenant and the principal's actor, the host's permission
 * decisions, the origin (channel and token, audited). With an `Idempotency-Key`, the end of the write unit that
 * produces the call's outcome stores it (`<prefix>invoice_idempotency`, in the same transaction, so a rolled-back unit
 * stores nothing): `$respond` turns a unit's result into the response to keep, or null for a unit that is not the last
 * one. Built per call, never kept in a service.
 *
 * @internal
 */
final class ApiCaller implements InvoiceCallerInterface
{
    private bool $stored = false;

    /**
     * @param Closure(mixed): ?InvoiceApiResult|null $respond
     */
    public function __construct(
        private readonly InvoiceApiCall $call,
        private readonly InvoiceAccessCheckerInterface $access,
        private readonly InvoiceStoreInterface $store,
        private readonly DateTimeImmutable $now,
        private readonly ?string $requestHash = null,
        private readonly ?Closure $respond = null,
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
    }

    /**
     * {@inheritDoc}
     */
    public function endUnit(mixed $result): void
    {
        if ($this->stored || $this->requestHash === null || $this->call->idempotencyKey === null || !$this->respond instanceof Closure) {
            return;
        }
        $response = ($this->respond)($result);
        if (!$response instanceof InvoiceApiResult) {
            return;
        }
        $this->store->add(new IdempotencyRecord($this->call->tenant->value, $this->call->idempotencyKey, $this->call->operation->value, $this->requestHash, ['status' => $response->status, 'body' => $response->body, 'headers' => $response->headers], $this->now)); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
        $this->stored = true; // @igor-ignore - per-call object, never a shared service
    }
}
