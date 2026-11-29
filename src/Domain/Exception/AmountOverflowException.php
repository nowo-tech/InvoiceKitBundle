<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use DomainException;

/**
 * An amount or an intermediate product of the tax engine beyond the 64-bit integer range (answered as the invalid
 * input `error.total_too_large`).
 */
final class AmountOverflowException extends DomainException
{
    /**
     * Wires the message.
     */
    public function __construct()
    {
        parent::__construct('The amounts are too large.');
    }
}
