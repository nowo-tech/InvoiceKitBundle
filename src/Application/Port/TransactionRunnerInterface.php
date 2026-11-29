<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Port;

/**
 * Runs the kit's units of work on its entity manager (contract §10): `write()` is a transaction-doctrine write unit
 * (replayed after a deadlock or a lock-wait timeout; 409 `CONFLICT_001` + Retry-After after the last attempt) around one
 * transaction that flushes before the commit; both forget the kit's entities when they finish (worker mode).
 */
interface TransactionRunnerInterface
{
    /**
     * Runs `$work` in a write unit and a transaction; flushes before the commit.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @throws DuplicateRowException a unique key refused a row (a racing writer)
     *
     * @return T
     */
    public function write(callable $work): mixed;

    /**
     * Runs a read and forgets the kit's entities afterwards.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function read(callable $work): mixed;
}
