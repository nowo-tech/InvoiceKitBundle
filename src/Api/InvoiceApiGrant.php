<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

/**
 * What a token may do (contract §15): a level and the ticks `amounts` (required by every operation, an invoice is all
 * amounts), `destructive` (draft deletion) and `fiscal` (issue and send, Q-IK-16).
 */
final readonly class InvoiceApiGrant
{
    /**
     * Wires the grant.
     */
    public function __construct(public InvoiceApiLevel $level, public bool $amounts = false, public bool $destructive = false, public bool $fiscal = false)
    {
    }

    /**
     * Whether the grant covers an operation's level and ticks.
     */
    public function covers(InvoiceApiOperation $operation): bool
    {
        return $this->level->includes($operation->level()) && $this->amounts
            && (!$operation->destructive() || $this->destructive)
            && (!$operation->fiscal() || $this->fiscal);
    }
}
