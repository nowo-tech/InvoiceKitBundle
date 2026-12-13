<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Bridge\ReportKit;

use Nowo\InvoiceKitBundle\Domain\Enum\RenderMode;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentRendererInterface;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceBrand;
use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use Nowo\ReportKitBundle\Contract\PdfDocumentRendererInterface;
use Nowo\ReportKitBundle\Contract\PdfOptions;

/**
 * {@see InvoiceDocumentRendererInterface} on ReportKit's closed PDF runner (`documents.report_kit: true`, ReportKit >=
 * 0.3 installed): the kit's template `@NowoInvoiceKitBundle/pdf/invoice.html.twig` (overridable) through
 * `PdfDocumentRendererInterface::render()` (no remote resource, no JavaScript; the logo travels as a `data:` URI), A4
 * portrait, page numbers at the bottom right; a draft carries a DRAFT watermark. Stateless.
 */
final readonly class ReportKitInvoiceRenderer implements InvoiceDocumentRendererInterface
{
    /** The template of an invoice. */
    public const TEMPLATE = '@NowoInvoiceKitBundle/pdf/invoice.html.twig';

    /**
     * Wires ReportKit's renderer.
     */
    public function __construct(private PdfDocumentRendererInterface $pdf)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function render(InvoiceDocument $document, InvoiceBrand $brand, RenderMode $mode): RenderedPdf
    {
        return new RenderedPdf($this->pdf->render(self::TEMPLATE, ['document' => $document, 'brand' => $brand, 'draft' => $mode === RenderMode::Draft], new PdfOptions(footerRight: '{PAGE_NUM} / {PAGE_COUNT}')));
    }
}
