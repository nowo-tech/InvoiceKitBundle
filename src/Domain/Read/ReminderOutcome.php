<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\ReminderStatus;

/**
 * The outcome of one reminder (block D2): the step claimed (null: none due any more, nothing written) and its state:
 * `sent`, `failed` (the sender refused it: the step is used up, never sent twice), `skipped` (no recipient), or null
 * with no step.
 */
final readonly class ReminderOutcome
{
    /**
     * Wires the outcome.
     */
    public function __construct(public string $invoiceId, public ?int $step = null, public ?ReminderStatus $status = null, public int $recipientCount = 0)
    {
    }
}
