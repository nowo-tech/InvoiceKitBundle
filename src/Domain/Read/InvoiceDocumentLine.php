<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

/**
 * One line as printed on the document: description, SKU, quantity and amounts already formatted with the invoice's
 * currency exponent, the VAT rate and the exemption mention key.
 */
final readonly class InvoiceDocumentLine
{
    /**
     * Wires the line.
     */
    public function __construct(
        public string $description,
        public ?string $sku,
        public string $quantity,
        public string $unitPrice,
        public ?string $discount,
        public string $base,
        public string $taxRate,
        public string $taxCategory,
        public ?string $exemptionCode,
    ) {
    }
}
