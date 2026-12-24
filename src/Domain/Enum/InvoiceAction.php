<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Actions on an invoice, allowed or not by its lifecycle and document type ({@see Lifecycle::allowsFor()}): services
 * refuse, pages hide the button, the API answers 409 INV_002. Block B adds `rectify` (an issued invoice), `convert`
 * and `withdraw` (an issued pro-forma); block D `pay` (record a payment: an issued or partially rectified invoice) and
 * `refund` (record a refund or void a payment: also a voided invoice, whose payments are returned).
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
    case Rectify       = 'rectify';
    case Convert       = 'convert';
    case Withdraw      = 'withdraw';
    case Pay           = 'pay';
    case Refund        = 'refund';
}
