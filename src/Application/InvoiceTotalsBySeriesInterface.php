<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceFilter;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceSeriesTotals;

/**
 * Totals grouped by series (D-20261129-24): the same {@see InvoiceFilter} as the list (drafts excluded when it names no
 * lifecycle), one grouped query, `view` + `amounts_view`. Each row: series key, label (current catalogue label, else the
 * latest snapshot), count and per-currency net / tax / recargo / withholding / total.
 */
interface InvoiceTotalsBySeriesInterface
{
    /**
     * The totals, ordered by series key.
     *
     * @return list<InvoiceSeriesTotals>
     *
     * @throws NotAvailableException|AccessDeniedException
     */
    public function totals(InvoiceFilter $filter = new InvoiceFilter()): array;
}
