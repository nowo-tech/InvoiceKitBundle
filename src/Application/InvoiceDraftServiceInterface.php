<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;

/**
 * Drafts (contract §6): create blank or from a source, update (optimistic version), delete, preview the next number
 * and the DRAFT PDF. Every call resolves tenant → feature gate → actor → permissions (`issue` + `amounts_view`).
 */
interface InvoiceDraftServiceInterface
{
    /**
     * A blank draft; its id.
     *
     * @throws NotAvailableException|AccessDeniedException|InvalidInputException
     */
    public function createBlank(DraftInput $input): string;

    /**
     * A draft with the source's lines, currency and customer (overrides applied); its id. Invoicing more than the
     * source is a warning re-checked at issue (Q-IK-22), never a refusal here.
     *
     * @throws NotAvailableException|AccessDeniedException|InvalidInputException
     */
    public function createFromSource(SourceRef $source, ?DraftInput $overrides = null): string;

    /**
     * Updates a draft at `$expectedVersion`; its new version.
     *
     * @throws NotAvailableException|AccessDeniedException|InvalidInputException
     * @throws ConflictException INV_001 stale, INV_002 not a draft
     */
    public function update(string $invoiceId, DraftInput $input, int $expectedVersion): int;

    /**
     * Deletes a draft at `$expectedVersion` (hard delete; no number, no gap).
     *
     * @throws NotAvailableException|AccessDeniedException
     * @throws ConflictException INV_001 stale, INV_002 not a draft
     */
    public function delete(string $invoiceId, int $expectedVersion): void;

    /**
     * The next number of a series (approximate, not reserved); null when the series is unknown.
     *
     * @throws NotAvailableException|AccessDeniedException
     */
    public function previewNumber(DocumentType $type, ?string $seriesKey): ?string;

    /**
     * The DRAFT-watermarked PDF of a draft (never stored).
     *
     * @throws NotAvailableException|AccessDeniedException
     * @throws RateLimitedException `rate_limits.preview`
     * @throws ConflictException INV_002 not a draft
     */
    public function previewPdf(string $invoiceId): RenderedPdf;

    /**
     * Changes the internal notes of any invoice (never printed; writable after issue); its new version.
     *
     * @throws NotAvailableException|AccessDeniedException|InvalidInputException
     * @throws ConflictException INV_001 stale
     */
    public function changeInternalNotes(string $invoiceId, ?string $notes, int $expectedVersion): int;
}
