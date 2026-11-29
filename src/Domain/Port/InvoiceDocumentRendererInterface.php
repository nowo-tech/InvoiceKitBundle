<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Enum\RenderMode;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceBrand;
use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use RuntimeException;

/**
 * Renders an invoice into a PDF (FR-011): the ReportKit bridge when installed; none ⇒ issuing still works and the
 * document stays `failed` until a renderer exists. Called outside every transaction (contract §9).
 */
interface InvoiceDocumentRendererInterface
{
    /**
     * The PDF of the document (`Draft`: a DRAFT watermark and no number, never stored).
     *
     * @throws RuntimeException the render failed
     */
    public function render(InvoiceDocument $document, InvoiceBrand $brand, RenderMode $mode): RenderedPdf;
}
