<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Actions on an invoice, allowed or not by its lifecycle ({@see Lifecycle::allows()}): services refuse, pages hide the
 * button, the API answers 409 INV_002.
 */
enum InvoiceAction: string
{
    case Edit          = 'edit';
    case Delete        = 'delete';
    case Issue         = 'issue';
    case Preview       = 'preview';
    case Pdf           = 'pdf';
    case Send          = 'send';
    case InternalNotes = 'internal_notes';
}
