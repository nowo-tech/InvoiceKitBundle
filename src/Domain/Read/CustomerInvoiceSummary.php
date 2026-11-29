<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;

/**
 * The invoices of one customer for a 360° panel: counts per lifecycle, delivery and payment status and overdue (with
 * `view`), and the totals and outstanding per currency only with `amounts_view` (null otherwise).
 */
final readonly class CustomerInvoiceSummary
{
    /**
     * @param array<string, int>                                         $byLifecycle lifecycle => count
     * @param array<string, int>                                         $byPayment   payment status => count (issued only)
     * @param array<string, array{total: int, outstanding: int}>|null $amounts     currency => totals of the issued ones
     */
    public function __construct(
        public CustomerRef $customer,
        public int $count,
        public array $byLifecycle,
        public array $byPayment,
        public int $unsent,
        public int $overdue,
        public ?array $amounts,
    ) {
    }
}
