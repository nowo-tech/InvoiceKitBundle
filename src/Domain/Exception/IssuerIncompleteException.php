<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use RuntimeException;

/**
 * Issuing refused while the issuer data is incomplete (422 `INV_003`, FR-002) with the list of missing fields.
 */
final class IssuerIncompleteException extends RuntimeException
{
    /** The code. */
    public const CODE = 'INV_003';

    /**
     * @param list<string> $missing missing field names
     */
    public function __construct(public readonly array $missing)
    {
        parent::__construct('The issuer data is incomplete.');
    }
}
