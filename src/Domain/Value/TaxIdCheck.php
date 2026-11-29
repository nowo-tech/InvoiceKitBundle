<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

/**
 * The answer of the tax id validator: valid or not, the recognised tax id (kind and country) and a reason key when
 * invalid (`error.tax_id_checksum`, `error.tax_id_format`).
 */
final readonly class TaxIdCheck
{
    /**
     * Wires the answer.
     */
    public function __construct(public bool $valid, public ?TaxId $taxId = null, public ?string $reason = null)
    {
    }
}
