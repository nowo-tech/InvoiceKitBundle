<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\Money;

/**
 * One rectifying invoice of an original (block B, `InvoiceDetail::$rectifiedBy`): id, number and issue date (null while
 * it is a draft), lifecycle, kind and total (negative when it reduces the original).
 */
final readonly class RectifyingInvoiceView
{
    /**
     * Wires the row.
     */
    public function __construct(public string $invoiceId, public ?string $number, public ?DateImmutable $issueDate, public Lifecycle $lifecycle, public RectificationKind $kind, public Money $total)
    {
    }
}
