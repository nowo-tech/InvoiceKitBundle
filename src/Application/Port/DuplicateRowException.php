<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Port;

use RuntimeException;
use Throwable;

use function preg_match;

/**
 * A unique key refused a row: another writer stored the same number, settings row or idempotency key first. Nothing of
 * the unit was committed.
 */
final class DuplicateRowException extends RuntimeException
{
    /**
     * The constraints and columns of the invoice number keys (`invoice_number_uniq`, `invoice_sequence_uniq`) as the
     * four engines name them: MySQL / MariaDB / PostgreSQL by the constraint name, SQLite by the table's columns.
     */
    private const NUMBER_KEYS = '/invoice_number_uniq|invoice_sequence_uniq|invoice\.number\b|invoice\.sequence_value\b/';

    /** Whether the refused key is an invoice number key (not an idempotency key or a settings row). */
    public readonly bool $numberKey;

    /**
     * Wraps the storage failure (its message is not kept: it may hold data; only which key refused it is).
     */
    public function __construct(Throwable $previous)
    {
        parent::__construct('A unique key refused the row.', 0, $previous);
        $this->numberKey = preg_match(self::NUMBER_KEYS, $previous->getMessage()) === 1;
    }
}
