<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Model;

use DateTimeImmutable;

use function is_resource;
use function is_string;
use function stream_get_contents;

/**
 * The stored PDF of an issued invoice (table `<prefix>invoice_document`, the default document store, Q-IK-19):
 * insert-only, with its lowercase SHA-256.
 */
class StoredDocument
{
    /**
     * Wires the row.
     *
     * @param string|resource $content
     */
    public function __construct(
        private string $invoiceId,
        private string $tenantId,
        private string $sha256,
        private mixed $content,
        private int $byteSize,
        private string $locale,
        private DateTimeImmutable $createdAt,
    ) {
    }

    /** The invoice. */
    public function getInvoiceId(): string
    {
        return $this->invoiceId;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The hash. */
    public function getSha256(): string
    {
        return $this->sha256;
    }

    /** The bytes. */
    public function getContent(): string
    {
        $content = $this->content;
        if (is_resource($content)) {
            // Read the stream without keeping the string: the mapped value must not change (no update of an insert-only row).
            return (string) stream_get_contents($content, -1, 0);
        }

        return is_string($content) ? $content : '';
    }

    /** The size in bytes. */
    public function getByteSize(): int
    {
        return $this->byteSize;
    }

    /** The document locale. */
    public function getLocale(): string
    {
        return $this->locale;
    }

    /** When it was stored. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
