<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

use function in_array;

/**
 * Lifecycle of an invoice (contract §8): draft → issued; an issued invoice → rectified partially → voided (block B,
 * rectifying invoices); an issued pro-forma → converted or withdrawn. Cancelled is block C. Every state but draft
 * allows the PDF and the internal notes.
 */
enum Lifecycle: string
{
    case Draft              = 'draft';
    case Issued             = 'issued';
    case RectifiedPartially = 'rectified_partially';
    case Voided             = 'voided';
    case Cancelled          = 'cancelled';
    case Converted          = 'converted';
    case Withdrawn          = 'withdrawn';

    /**
     * Whether the action is allowed in this state for an invoice (document type `invoice`).
     */
    public function allows(InvoiceAction $action): bool
    {
        return $this->allowsFor(DocumentType::Invoice, $action);
    }

    /**
     * Whether the action is allowed in this state for a document type (the one table services, pages and the API use).
     * Only an issued (or partially rectified) **invoice** can be rectified: a rectifying invoice cannot be rectified in
     * v1, nor a pro-forma (the rectification service answers both with 422 `INV_015`). Only an issued pro-forma can be
     * converted or withdrawn. Block D: payments only on an invoice (never a draft, a rectifying invoice, a pro-forma):
     * `pay` while issued or partially rectified, `refund` (a refund or the void of a payment) also once voided.
     */
    public function allowsFor(DocumentType $type, InvoiceAction $action): bool
    {
        if ($this === self::Draft) {
            return match ($action) {
                InvoiceAction::Edit, InvoiceAction::Delete, InvoiceAction::Issue, InvoiceAction::Preview => true,
                default                                                                                  => false,
            };
        }

        return match ($action) {
            InvoiceAction::Pdf, InvoiceAction::InternalNotes => true,
            InvoiceAction::Send                              => $this !== self::Cancelled && $this !== self::Withdrawn,
            InvoiceAction::Rectify                           => $type === DocumentType::Invoice && ($this === self::Issued || $this === self::RectifiedPartially),
            InvoiceAction::Convert, InvoiceAction::Withdraw  => $type === DocumentType::Proforma && $this === self::Issued,
            InvoiceAction::Pay                               => $type === DocumentType::Invoice && ($this === self::Issued || $this === self::RectifiedPartially),
            InvoiceAction::Refund                            => $type === DocumentType::Invoice && in_array($this, [self::Issued, self::RectifiedPartially, self::Voided], true),
            default                                          => false,
        };
    }

    /**
     * Whether the invoice carries a number (every state but draft).
     */
    public function isIssued(): bool
    {
        return $this !== self::Draft;
    }
}
