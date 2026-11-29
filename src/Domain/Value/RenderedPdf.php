<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function str_starts_with;
use function strlen;

/**
 * The bytes of a rendered PDF (starting with `%PDF-`, at most 10 MiB) and their SHA-256, computed on construction.
 */
final readonly class RenderedPdf
{
    /** Largest document (10 MiB). */
    public const MAX_BYTES = 10_485_760;

    /** The hash of the bytes. */
    public DocumentHash $hash;

    /**
     * @throws InvalidArgumentException not a PDF, or too large
     */
    public function __construct(public string $bytes)
    {
        if (!str_starts_with($bytes, '%PDF-') || strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('A rendered document is a PDF of at most 10 MiB.');
        }
        $this->hash = DocumentHash::of($bytes);
    }

    /**
     * The size in bytes.
     */
    public function size(): int
    {
        return strlen($this->bytes);
    }
}
