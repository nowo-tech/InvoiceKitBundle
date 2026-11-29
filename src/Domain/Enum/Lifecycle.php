<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Lifecycle of an invoice (contract §8). Block A: draft → issued. The rectification, cancellation and pro-forma states
 * exist for the later blocks and allow only reads, the PDF, sending and internal notes.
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
     * Whether the action is allowed in this state (the one table services, pages and the API use).
     */
    public function allows(InvoiceAction $action): bool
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
