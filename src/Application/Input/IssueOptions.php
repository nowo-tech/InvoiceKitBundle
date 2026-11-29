<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Input;

/**
 * Options of an issue (contract §6): confirm invoicing more than the source (Q-IK-22, audited). The VIES confirmation
 * comes with block B.
 */
final readonly class IssueOptions
{
    /**
     * Wires the options.
     */
    public function __construct(public bool $confirmOverInvoicing = false)
    {
    }
}
