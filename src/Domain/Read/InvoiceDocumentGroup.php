<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

/**
 * One tax group as printed (formatted amounts; EUR counter-values for a non-euro invoice; the recargo rate as a decimal,
 * null when the group has none).
 */
final readonly class InvoiceDocumentGroup
{
    /**
     * Wires the group.
     */
    public function __construct(
        public string $taxCategory,
        public string $taxRate,
        public ?string $exemptionCode,
        public string $base,
        public string $tax,
        public string $surcharge,
        public ?string $taxEur = null,
        public ?string $surchargeRate = null,
    ) {
    }
}
