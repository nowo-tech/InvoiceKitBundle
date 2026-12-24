<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;

/**
 * What a rectifying invoice rectifies (block B, `InvoiceDetail::$rectifies`): the original's id, its number and issue
 * date (snapshot taken when the rectifying draft was made), the kind and the cause.
 */
final readonly class RectificationView
{
    /**
     * Wires the reference.
     */
    public function __construct(public string $invoiceId, public string $number, public DateImmutable $issueDate, public RectificationKind $kind, public RectificationCause $cause)
    {
    }
}
