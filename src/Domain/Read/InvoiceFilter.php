<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;

use function count;
use function mb_strlen;
use function preg_match;

/**
 * The one invoice filter shared by the list, the totals by series and the exports (D-20261129-24): document types,
 * status dimensions, customer, series keys (several; historic keys of archived series allowed, at most 50, each
 * matching the series key pattern), issue date range, currency, source and a text matching the number or the customer
 * name. The totals by series exclude drafts when no lifecycle is given.
 */
final readonly class InvoiceFilter
{
    /** Most series keys in one filter. */
    public const MAX_SERIES = 50;

    /**
     * @param list<DocumentType>   $types
     * @param list<Lifecycle>      $lifecycles
     * @param list<DeliveryStatus> $deliveries
     * @param list<PaymentStatus>  $payments
     * @param list<string>         $seriesKeys
     *
     * @throws InvalidArgumentException too many or malformed series keys, a text over 100 characters
     */
    public function __construct(
        public array $types = [],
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
    ) {
        if (count($seriesKeys) > self::MAX_SERIES || ($text !== null && mb_strlen($text) > 100)) {
            throw new InvalidArgumentException('At most 50 series keys and a text of at most 100 characters.');
        }
        foreach ($seriesKeys as $key) {
            if (preg_match(InvoiceSeries::KEY_PATTERN, $key) !== 1) {
                throw new InvalidArgumentException('A series key is 1 to 32 characters of a-z, 0-9, "_" or "-", starting with a letter.');
            }
        }
    }
}
