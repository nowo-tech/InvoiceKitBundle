<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;

/**
 * A rectified invoice as the issue participant needs it (block C request 2, VeriFactu `FacturasRectificadas`): its
 * number and issue date.
 */
final readonly class RectifiedInvoiceRef
{
    /**
     * Wires the reference.
     */
    public function __construct(public string $number, public DateImmutable $issueDate)
    {
    }
}
