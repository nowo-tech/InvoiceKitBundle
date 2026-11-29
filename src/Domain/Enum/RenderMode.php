<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * How a document is rendered: final (stored once at issue) or draft (DRAFT watermark, never stored).
 */
enum RenderMode: string
{
    case Final = 'final';
    case Draft = 'draft';
}
