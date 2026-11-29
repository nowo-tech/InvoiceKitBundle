<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

/**
 * One search result of the host's customer port: the reference, a label and an optional hint (tax id, city).
 */
final readonly class CustomerOption
{
    /**
     * Wires the option.
     */
    public function __construct(public CustomerRef $ref, public string $label, public ?string $hint = null)
    {
        Text::line($label, 200, 'A customer label');
    }
}
