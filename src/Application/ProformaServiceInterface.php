<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceView;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\TransactionContract\ConcurrencyConflict;

/**
 * Pro-forma documents after their issue (block B, FR-022). A pro-forma is drafted with
 * {@see InvoiceDraftServiceInterface} (`DraftInput::$type = proforma`, its own default series) and issued with
 * {@see InvoiceIssuerServiceInterface} (no issue participant, no payments, no reminders, never in the register nor in
 * the amounts of `counts()`); here it becomes an invoice draft or is withdrawn. Needs `issue` + `amounts_view`.
 */
interface ProformaServiceInterface
{
    /**
     * Creates an invoice draft with the pro-forma's customer, lines, source, currency, rate and tax choices (default
     * invoice series), linked both ways, and moves the pro-forma to `converted`. The draft is inserted first, then the
     * pro-forma is locked and re-checked in the same unit.
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException INV_002 not an issued pro-forma (a draft, already converted or withdrawn, another type)
     * @throws ConcurrencyConflict CONFLICT_001
     */
    public function convertToInvoice(InvoiceId $proforma): InvoiceView;

    /**
     * Moves an issued pro-forma to `withdrawn` (it stays readable; its PDF is kept).
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException INV_002 not an issued pro-forma
     * @throws ConcurrencyConflict CONFLICT_001
     */
    public function withdraw(InvoiceId $proforma): void;
}
