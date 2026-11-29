<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Port;

use RuntimeException;
use Throwable;

use function preg_match;
use function preg_replace;
use function trim;

/**
 * A unique key refused a row: another writer stored the same number, settings row or idempotency key first. Nothing of
 * the unit was committed.
 */
final class DuplicateRowException extends RuntimeException
{
    /**
     * The constraint names of the invoice number keys (`<prefix>invoice_number_uniq`, `<prefix>invoice_sequence_uniq`):
     * MySQL 8 qualifies them with the table (`nowo_invoice.nowo_invoice_number_uniq`).
     */
    private const NUMBER_CONSTRAINTS = '/(?:\A|\.)[^.\s]*invoice_(?:number|sequence)_uniq\z/D';

    /** The columns SQLite names instead (`nowo_invoice.tenant_id, nowo_invoice.number`): any of the two key columns. */
    private const NUMBER_COLUMNS = '/(?:\A|,\s*)[^,\s]*invoice\.(?:number|sequence_value)(?=,|\z)/D';

    /** Whether the refused key is an invoice number key (not an idempotency key or a settings row). */
    public readonly bool $numberKey;

    /**
     * Wraps the storage failure (its message is not kept: it may hold data; only which key refused it is).
     */
    public function __construct(Throwable $previous)
    {
        parent::__construct('A unique key refused the row.', 0, $previous);
        $this->numberKey = $this->isNumberKey($this->driverMessage($previous));
    }

    /**
     * Whether the driver's message names a number key. The message is read by its fixed structure, after the optional
     * `SQLSTATE[…]: <class>: <code>` and `ERROR:` prefixes, and only the constraint name (MySQL / MariaDB: the
     * `for key '…'` that ends the message; PostgreSQL: the `unique constraint "…"` that starts it, before its DETAIL)
     * or the SQLite column list is matched, never the duplicated values the message also holds: a caller-chosen
     * `Idempotency-Key` such as `invoice_number_uniq` is a value (audit ZEV-v-I1).
     */
    private function isNumberKey(string $message): bool
    {
        $text = (string) preg_replace('/\A(?:SQLSTATE\[\w{5}\]:\s*(?:[^:\d\r\n]*:\s*\d+\s+)?)?(?:ERROR:\s+)?/', '', trim($message));
        if (preg_match("/\\ADuplicate entry '.*' for key '([^']*)'\\z/s", $text, $m) === 1 || preg_match('/\Aduplicate key value violates unique constraint "([^"]*)"/', $text, $m) === 1) {
            return preg_match(self::NUMBER_CONSTRAINTS, $m[1]) === 1;
        }
        if (preg_match('/\AUNIQUE constraint failed: ([^\r\n]*)/', $text, $m) === 1) {
            return preg_match(self::NUMBER_COLUMNS, trim($m[1])) === 1;
        }

        return false;
    }

    /**
     * The message of the innermost failure: the driver's own text, without the query and parameters DBAL prepends.
     */
    private function driverMessage(Throwable $failure): string
    {
        while ($failure->getPrevious() instanceof Throwable) {
            $failure = $failure->getPrevious();
        }

        return $failure->getMessage();
    }
}
