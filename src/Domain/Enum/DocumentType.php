<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Document types (contract §4): invoices, rectifying invoices (block B, from an issued invoice) and pro-formas (block B:
 * no fiscal value, never through the issue participant, converted into an invoice or withdrawn).
 */
enum DocumentType: string
{
    case Invoice    = 'invoice';
    case Rectifying = 'rectifying';
    case Proforma   = 'proforma';
}
