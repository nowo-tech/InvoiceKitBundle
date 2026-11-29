<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * The stored document of an invoice: none (draft), pending (issued, not stored yet), stored, failed (retried by the render command), removed (deleted after the retention period, its hash kept, Q-IK-18).
 */
enum PdfStatus: string
{
    case None    = 'none';
    case Pending = 'pending';
    case Stored  = 'stored';
    case Failed  = 'failed';
    case Removed = 'removed';
}
