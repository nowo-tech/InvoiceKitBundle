<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceSeriesTotals;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceTotalsQuery;

/**
 * Totals grouped by series and currency (D-20261129-24): count and Σ net / tax / total of the issued documents, one
 * grouped query, `view` + `amounts_view`.
 */
interface InvoiceTotalsBySeriesInterface
{
    /**
     * The totals, ordered by series key then currency.
     *
     * @return list<InvoiceSeriesTotals>
     *
     * @throws NotAvailableException|AccessDeniedException
     */
    public function totals(InvoiceTotalsQuery $query = new InvoiceTotalsQuery()): array;
}
