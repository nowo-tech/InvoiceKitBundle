<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Input;

/**
 * Options of an issue (contract §6): confirm invoicing more than the source (Q-IK-22, audited), and confirm the
 * intra-EU reverse charge although the VIES answer is invalid or unavailable (block B, FR-023: never silently; audited
 * `invoice.vies_overridden` with the status, never the VAT number).
 */
final readonly class IssueOptions
{
    /**
     * Wires the options.
     */
    public function __construct(public bool $confirmOverInvoicing = false, public bool $confirmViesFailure = false)
    {
    }
}
