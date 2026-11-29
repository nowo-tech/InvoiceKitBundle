<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Document types (contract §4). Block A drafts and issues invoices; rectifying invoices and pro-formas come with block B.
 */
enum DocumentType: string
{
    case Invoice    = 'invoice';
    case Rectifying = 'rectifying';
    case Proforma   = 'proforma';
}
