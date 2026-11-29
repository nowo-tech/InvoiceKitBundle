<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Read\CustomerInvoiceSummary;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDetail;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListResult;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesOption;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesUsage;
use Nowo\InvoiceKitBundle\Domain\Read\SourceLedgerView;
use Nowo\InvoiceKitBundle\Domain\Read\StoredPdf;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;

/**
 * Reads (contract §6): every call needs `view` and `amounts_view` (an invoice is all amounts, FR-014), except
 * {@see self::counts()} (counts with `view`, amounts with `amounts_view`). The PDF is rate-limited (`rate_limits.pdf`,
 * 429 `RATE_001`).
 */
interface InvoiceReaderInterface
{
    /**
     * One page of the list.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function list(InvoiceListQuery $query): InvoiceListResult;

    /**
     * One invoice.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function get(string $invoiceId): InvoiceDetail;

    /**
     * The stored PDF, its hash re-checked.
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException INV_011 not stored yet, INV_002 a draft
     * @throws DocumentTamperedException the bytes no longer match the hash
     * @throws RateLimitedException
     */
    public function pdf(string $invoiceId): StoredPdf;

    /**
     * What a source has been invoiced.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function sourceLedger(SourceRef $source): SourceLedgerView;

    /**
     * The tenant's series of a type with the default flag and the next-number preview.
     *
     * @throws AccessDeniedException|NotAvailableException
     *
     * @return list<SeriesOption>
     */
    public function series(DocumentType $type = DocumentType::Invoice): array;

    /**
     * Every series key of the type that has documents, archived ones included (the series filter, D-20261129-24).
     *
     * @throws AccessDeniedException|NotAvailableException
     *
     * @return list<SeriesUsage>
     */
    public function seriesInUse(DocumentType $type = DocumentType::Invoice): array;

    /**
     * The invoices of one customer for a 360° panel: counts and statuses need `view` only; the amounts are filled only
     * with `amounts_view`.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function counts(CustomerRef $customer): CustomerInvoiceSummary;
}
