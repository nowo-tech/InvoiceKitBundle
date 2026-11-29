<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

/**
 * The operations of `/invoicing/v1` and their agent tools (contract §15; catalogue `tests/Contract/invoicing-api-v1.json`).
 */
enum InvoiceApiOperation: string
{
    case InvoicesList   = 'invoices.list';
    case InvoiceGet     = 'invoice.get';
    case InvoicePdf     = 'invoice.pdf';
    case SeriesList     = 'series.list';
    case SeriesTotals   = 'series.totals';
    case SourceLedger   = 'source.ledger';
    case DraftCreate    = 'draft.create';
    case DraftUpdate    = 'draft.update';
    case DraftDelete    = 'draft.delete';
    case InvoiceIssue   = 'invoice.issue';
    case InvoiceSend    = 'invoice.send';

    /**
     * The agent tool name.
     */
    public function tool(): string
    {
        return match ($this) {
            self::InvoicesList => 'invoice_list',
            self::InvoiceGet   => 'invoice_get',
            self::InvoicePdf   => 'invoice_pdf_info',
            self::SeriesList   => 'invoice_series_list',
            self::SeriesTotals => 'invoice_series_totals',
            self::SourceLedger => 'invoice_source_ledger',
            self::DraftCreate  => 'invoice_draft_create',
            self::DraftUpdate  => 'invoice_draft_update',
            self::DraftDelete  => 'invoice_draft_delete',
            self::InvoiceIssue => 'invoice_issue',
            self::InvoiceSend  => 'invoice_send',
        };
    }

    /**
     * The level the grant needs.
     */
    public function level(): InvoiceApiLevel
    {
        return match ($this) {
            self::DraftCreate, self::DraftUpdate, self::DraftDelete, self::InvoiceIssue, self::InvoiceSend => InvoiceApiLevel::Issue,
            default                                                                                        => InvoiceApiLevel::View,
        };
    }

    /**
     * Whether the grant needs the `destructive` tick.
     */
    public function destructive(): bool
    {
        return $this === self::DraftDelete;
    }

    /**
     * Whether the grant needs the `fiscal` tick (and, on the agent channel, `api.mcp.allow_fiscal`).
     */
    public function fiscal(): bool
    {
        return $this === self::InvoiceIssue || $this === self::InvoiceSend;
    }

    /**
     * Whether it writes (Idempotency-Key on POST, If-Match on an existing invoice).
     */
    public function writes(): bool
    {
        return $this->level() === InvoiceApiLevel::Issue;
    }

    /**
     * Whether it changes an existing invoice at a version (If-Match).
     */
    public function versioned(): bool
    {
        return $this === self::DraftUpdate || $this === self::DraftDelete || $this === self::InvoiceIssue;
    }
}
