<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

/**
 * One page of the invoice list.
 */
final readonly class InvoiceListResult
{
    /**
     * @param list<InvoiceView> $items
     */
    public function __construct(public array $items, public int $total, public int $page, public int $perPage)
    {
    }
}
