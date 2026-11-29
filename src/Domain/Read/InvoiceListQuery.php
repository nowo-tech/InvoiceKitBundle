<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;

use function in_array;
use function mb_strlen;

/**
 * Filters, sort and page of the invoice list (FR-013, D-20261129-24: several series at once). Dates filter the issue
 * date; the text matches the number or the customer name.
 */
final readonly class InvoiceListQuery
{
    /** Sortable columns. */
    public const SORTS = ['issue_date', 'number', 'customer', 'total', 'created_at', 'due_date'];

    /** Rows per page choices. */
    public const PER_PAGE = [10, 25, 50, 100];

    /**
     * @param list<Lifecycle>      $lifecycles
     * @param list<DeliveryStatus> $deliveries
     * @param list<PaymentStatus>  $payments
     * @param list<string>         $seriesKeys
     *
     * @throws InvalidArgumentException an unknown sort, direction, page or page size
     */
    public function __construct(
        public array $lifecycles = [],
        public array $deliveries = [],
        public array $payments = [],
        public ?bool $overdue = null,
        public ?CustomerRef $customer = null,
        public array $seriesKeys = [],
        public ?DateImmutable $from = null,
        public ?DateImmutable $to = null,
        public ?string $currency = null,
        public ?SourceRef $source = null,
        public ?string $text = null,
        public string $sort = 'created_at',
        public string $direction = 'desc',
        public int $page = 1,
        public int $perPage = 25,
    ) {
        if (!in_array($sort, self::SORTS, true) || ($direction !== 'asc' && $direction !== 'desc') || $page < 1 || $page > 10_000 || !in_array($perPage, self::PER_PAGE, true) || ($text !== null && mb_strlen($text) > 100)) {
            throw new InvalidArgumentException('Unknown sort, direction, page or page size.');
        }
    }
}
