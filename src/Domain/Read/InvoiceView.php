<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;

/**
 * One invoice as a list row (contract §6): status dimensions, number, series key and label snapshot, dates, customer
 * name, currency and totals (minor units), derived overdue. Customer names are untrusted text (printed escaped).
 */
final readonly class InvoiceView
{
    /**
     * Wires the row.
     */
    public function __construct(
        public string $id,
        public DocumentType $type,
        public Lifecycle $lifecycle,
        public string $seriesKey,
        public string $seriesLabel,
        public ?string $number,
        public ?DateImmutable $issueDate,
        public ?DateImmutable $dueDate,
        public ?string $customerName,
        public string $currency,
        public int $exponent,
        public int $netMinor,
        public int $taxMinor,
        public int $totalMinor,
        public DeliveryStatus $delivery,
        public PaymentStatus $payment,
        public PdfStatus $pdf,
        public int $outstandingMinor,
        public bool $overdue,
        public int $version,
        public DateTimeImmutable $createdAt,
    ) {
    }
}
