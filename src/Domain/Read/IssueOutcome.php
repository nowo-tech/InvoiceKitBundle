<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;

/**
 * The outcome of an issue (contract §6): the number, the new version, the document status after the render (stored,
 * or failed / pending to be retried), the VeriFactu status (block C) and warning keys.
 */
final readonly class IssueOutcome
{
    /**
     * @param list<string> $warnings
     */
    public function __construct(public string $invoiceId, public string $number, public int $version, public PdfStatus $pdf, public VerifactuStatus $verifactu = VerifactuStatus::Off, public array $warnings = [])
    {
    }
}
