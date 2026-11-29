<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

/**
 * What the host's mail sender answers once the e-mail is handed over: an optional message reference (≤ 128).
 */
final readonly class InvoiceSentMailRef
{
    /**
     * Wires the reference.
     */
    public function __construct(public ?string $reference = null)
    {
        Text::optionalLine($reference, 128, 'A mail reference');
    }
}
