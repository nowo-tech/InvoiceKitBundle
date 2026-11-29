<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use InvalidArgumentException;

use function in_array;

/**
 * The invoice list (FR-013): the shared {@see InvoiceFilter}, server sort, page and rows per page.
 */
final readonly class InvoiceListQuery
{
    /** Sortable columns. */
    public const SORTS = ['issue_date', 'number', 'customer', 'total', 'created_at', 'due_date'];

    /** Rows per page choices. */
    public const PER_PAGE = [10, 25, 50, 100];

    /**
     * @throws InvalidArgumentException an unknown sort, direction, page or page size
     */
    public function __construct(
        public InvoiceFilter $filter = new InvoiceFilter(),
        public string $sort = 'created_at',
        public string $direction = 'desc',
        public int $page = 1,
        public int $perPage = 25,
    ) {
        if (!in_array($sort, self::SORTS, true) || ($direction !== 'asc' && $direction !== 'desc') || $page < 1 || $page > 10_000 || !in_array($perPage, self::PER_PAGE, true)) {
            throw new InvalidArgumentException('Unknown sort, direction, page or page size.');
        }
    }
}
