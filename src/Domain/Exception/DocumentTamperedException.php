<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use RuntimeException;

/**
 * The stored PDF no longer matches the hash recorded at issue (500; the bytes are never served, a critical log and an
 * `invoice.document_tampered` audit entry are written).
 */
final class DocumentTamperedException extends RuntimeException
{
    /**
     * Wires the message.
     */
    public function __construct()
    {
        parent::__construct('The stored document does not match its hash.');
    }
}
