<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDetail;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListResult;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesOption;
use Nowo\InvoiceKitBundle\Domain\Read\SourceLedgerView;
use Nowo\InvoiceKitBundle\Domain\Read\StoredPdf;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;

/**
 * Reads (contract §6): every call needs `view` and `amounts_view` (an invoice is all amounts, FR-014).
 */
interface InvoiceReaderInterface
{
    /**
     * One page of the list.
     *
     * @throws NotAvailableException|AccessDeniedException
     */
    public function list(InvoiceListQuery $query): InvoiceListResult;

    /**
     * One invoice.
     *
     * @throws NotAvailableException|AccessDeniedException
     */
    public function get(string $invoiceId): InvoiceDetail;

    /**
     * The stored PDF, its hash re-checked.
     *
     * @throws NotAvailableException|AccessDeniedException
     * @throws ConflictException INV_011 not stored yet, INV_002 a draft
     * @throws DocumentTamperedException the bytes no longer match the hash
     */
    public function pdf(string $invoiceId): StoredPdf;

    /**
     * What a source has been invoiced.
     *
     * @throws NotAvailableException|AccessDeniedException
     */
    public function sourceLedger(SourceRef $source): SourceLedgerView;

    /**
     * The tenant's series of a type with the default flag and the next-number preview.
     *
     * @return list<SeriesOption>
     *
     * @throws NotAvailableException|AccessDeniedException
     */
    public function series(DocumentType $type = DocumentType::Invoice): array;
}
