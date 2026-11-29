<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Doctrine;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\InvoiceKitBundle\Domain\Model\StoredDocument;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The default {@see InvoiceDocumentStoreInterface} (Q-IK-19): a database blob in `<prefix>invoice_document`,
 * insert-only, written inside the caller's "store document" unit (a second put for the same invoice keeps the first
 * bytes). `remove()` runs only in the retention redaction (the invoice moves to `removed` in the same flush). Stateless.
 */
final readonly class DatabaseDocumentStore implements InvoiceDocumentStoreInterface
{
    /**
     * Wires the runner.
     */
    public function __construct(private DoctrineTransactionRunner $runner)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function put(TenantRef $tenant, string $invoiceId, RenderedPdf $pdf, string $locale): void
    {
        if ($this->row($tenant, $invoiceId) instanceof StoredDocument) {
            return;
        }
        $this->runner->manager()->persist(new StoredDocument($invoiceId, $tenant->value, $pdf->hash->value, $pdf->bytes, $pdf->size(), $locale, new DateTimeImmutable('now', new DateTimeZone('UTC')))); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
    }

    /**
     * {@inheritDoc}
     */
    public function get(TenantRef $tenant, string $invoiceId): ?string
    {
        return $this->row($tenant, $invoiceId)?->getContent();
    }

    /**
     * {@inheritDoc}
     */
    public function remove(TenantRef $tenant, string $invoiceId): void
    {
        $row = $this->row($tenant, $invoiceId);
        if ($row instanceof StoredDocument) {
            $this->runner->manager()->remove($row); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
    }

    private function row(TenantRef $tenant, string $invoiceId): ?StoredDocument
    {
        $row = $this->runner->manager()->find(StoredDocument::class, $invoiceId);

        return $row instanceof StoredDocument && $row->getTenantId() === $tenant->value && $row->getInvoiceId() === $invoiceId ? $row : null;
    }
}
