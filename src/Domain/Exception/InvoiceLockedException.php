<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use LogicException;

/**
 * A fiscal mutator called on an issued invoice (contract §11; mapped to 409 `INV_002`): issued invoices are immutable.
 */
final class InvoiceLockedException extends LogicException
{
    /**
     * Wires the message.
     */
    public function __construct()
    {
        parent::__construct('An issued invoice cannot change.');
    }
}
