<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceAccess;
use Nowo\InvoiceKitBundle\Application\InvoiceContext;
use Nowo\InvoiceKitBundle\Application\Port\IdGeneratorInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceRateLimiterInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAuditSinkInterface;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * The collaborators every service shares: access, store, runner, ids, audit sink and event dispatcher, and the write
 * unit with its after-commit effects. Stateless.
 *
 * @internal
 */
final readonly class KitSupport
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        public InvoiceAccess $access,
        public InvoiceStoreInterface $store,
        public TransactionRunnerInterface $runner,
        public IdGeneratorInterface $ids,
        public InvoiceAuditSinkInterface $sink,
        public ?EventDispatcherInterface $dispatcher = null,
        public ?InvoiceRateLimiterInterface $limits = null,
    ) {
    }

    /**
     * Takes one token of a rate-limit bucket for the call's tenant and actor (the API's token when there is one).
     *
     * @throws RateLimitedException
     */
    public function limit(InvoiceContext $context, string $bucket): void
    {
        $origin = $context->caller->origin();
        $this->limits?->consume($bucket, $origin->tokenId !== null ? 'token|' . $origin->tokenId : $context->tenant->value . '|' . $context->actor->value);
    }

    /**
     * A copy bound to another caller for one call.
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($this->access->as($caller), $this->store, $this->runner, $this->ids, $this->sink, $this->dispatcher, $this->limits);
    }

    /**
     * Runs one write unit for the call: the caller's begin / end hooks inside, the effects released after the commit.
     *
     * @template T
     *
     * @param callable(Effects): T $work
     *
     * @return T
     */
    public function write(InvoiceContext $context, callable $work): mixed
    {
        $effects = new Effects();
        $result  = $this->runner->write(static function () use ($context, $work, $effects): mixed { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $effects->clear();
            $context->caller->beginUnit();
            $result = $work($effects);
            $context->caller->endUnit($result);

            return $result;
        });
        $effects->release($this->dispatcher, $this->sink);

        return $result;
    }

    /**
     * Keeps an audit entry of the call.
     *
     * @param array<string, bool|int|string|list<string>> $data
     */
    public function audit(Effects $effects, InvoiceContext $context, string $action, ?string $invoiceId, ?string $number = null, array $data = []): void
    {
        $origin = $context->caller->origin();
        if ($origin->tokenId !== null) {
            $data['token'] = $origin->tokenId;
        }
        $effects->audit(new AuditEntry($context->tenant, $context->actor, $action, $context->now, $invoiceId, $number, $data, $origin->channel));
    }

    /**
     * The tenant's invoice (locked when `$lock`), or 404.
     *
     * @throws NotAvailableException
     */
    public function invoice(InvoiceContext $context, string $id, bool $lock = false): Invoice
    {
        $invoice = InvoiceId::isValid($id) ? $this->store->invoice($context->tenant, $id, $lock) : null;

        return $invoice ?? throw new NotAvailableException();
    }

    /**
     * The tenant's draft at `$expectedVersion`, locked.
     *
     * @throws NotAvailableException
     * @throws ConflictException INV_001 stale, INV_002 not a draft
     */
    public function draft(InvoiceContext $context, string $id, ?int $expectedVersion): Invoice
    {
        $invoice = $this->invoice($context, $id, true);
        if ($expectedVersion !== null && $invoice->getVersion() !== $expectedVersion) {
            throw new ConflictException(ConflictException::STALE);
        }
        try {
            $invoice->assertDraft();
        } catch (InvoiceLockedException $e) {
            throw new ConflictException(ConflictException::STATE, null, $e);
        }

        return $invoice;
    }
}
