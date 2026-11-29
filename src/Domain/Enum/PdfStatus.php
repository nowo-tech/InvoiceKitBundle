<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * The stored document of an invoice: none (draft), pending (issued, not stored yet), stored, failed (retried by the render command).
 */
enum PdfStatus: string
{
    case None = 'none';
    case Pending = 'pending';
    case Stored = 'stored';
    case Failed = 'failed';
}
