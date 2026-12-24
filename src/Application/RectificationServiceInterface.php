<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Input\RectificationInput;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceView;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\TransactionContract\ConcurrencyConflict;

/**
 * Rectifying invoices (block B, FR-020 / FR-021; contract §21): a rectifying draft from an issued invoice, by differences
 * (corrective lines typed, negative amounts allowed) or full (the original's lines negated, not editable), with the
 * cause `R1` – `R4`, in the tenant's default rectifying series unless another is given. The draft keeps the original's
 * id, number and issue date (snapshot), customer, currency, rate and tax treatment; it is edited and deleted with
 * {@see InvoiceDraftServiceInterface} and issued with {@see InvoiceIssuerServiceInterface}, whose unit locks the
 * original, re-reads it and checks the cumulative limit (`INV_014`). Needs `issue` + `amounts_view`.
 */
interface RectificationServiceInterface
{
    /**
     * A rectifying draft of the issued invoice `$original` (read without a lock: the limit is checked at the issue).
     *
     * @throws AccessDeniedException|NotAvailableException the original is missing or another tenant's: 404
     * @throws InvalidInputException INV_015 a rectifying invoice or a pro-forma (not rectifiable in v1), INV_014 the
     *                               original is already voided, INV_004 series, INPUT_001 lines / notes
     * @throws ConflictException INV_002 the original is a draft (or not rectifiable in its state)
     * @throws ConcurrencyConflict CONFLICT_001
     */
    public function createDraft(InvoiceId $original, RectificationInput $input): InvoiceView;
}
