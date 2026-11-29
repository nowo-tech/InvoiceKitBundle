<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

/**
 * The stored PDF of an issued invoice, its hash re-checked: bytes, hash and a safe file name (`<number>.pdf` with the
 * number's characters only).
 */
final readonly class StoredPdf
{
    /**
     * Wires the document.
     */
    public function __construct(public string $invoiceId, public string $number, public string $bytes, public string $hash, public string $fileName)
    {
    }
}
