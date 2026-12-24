<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * The state of one reminder step of an invoice (block D2, FR-041): recorded before the mail is handed over
 * (`pending`), then `sent` or `failed`; `skipped` when the invoice had no recipient to remind (the step is used up, so
 * a sweep never picks it again).
 */
enum ReminderStatus: string
{
    case Pending = 'pending';
    case Sent    = 'sent';
    case Failed  = 'failed';
    case Skipped = 'skipped';
}
