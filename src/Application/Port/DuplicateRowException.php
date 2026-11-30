<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Port;

use PDOException;
use RuntimeException;
use Throwable;

use function is_string;
use function method_exists;
use function preg_match;
use function strlen;
use function strtok;
use function substr;
use function trim;

/**
 * A unique key refused a row: another writer stored the same number, settings row or idempotency key first. Nothing of
 * the unit was committed.
 */
final class DuplicateRowException extends RuntimeException
{
    /**
     * The constraint names of the invoice number keys are `<prefix>invoice_number_uniq` and `<prefix>invoice_sequence_uniq`
     * (MySQL 8 qualifies them with the table). Here: a name in a text that holds no values (PostgreSQL's first line).
     */
    private const NUMBER_NAME = '/(?<![\w.])(?:\w+\.)?\w*invoice_(?:number|sequence)_uniq(?!\w)/';

    /** MySQL / MariaDB: the name of the key, which must be the whole of the last quoted token (anchored, qualified or not). */
    private const NUMBER_KEY_NAME = '/\A(?:\w+\.)?\w*invoice_(?:number|sequence)_uniq\z/';

    /** MySQL / MariaDB: the text between the last two quote marks of any language (`… '<key>'` plus words after it or not). */
    private const LAST_QUOTED = '/[\'"`´‘’“”«»「」]([^\'"`´‘’“”«»「」]*)[\'"`´‘’“”«»「」][^\'"`´‘’“”«»「」]*\z/u';

    /**
     * MySQL / MariaDB: a printf placeholder the server left unfilled in a broken translation, as a whole quoted token
     * (MariaDB sw: the rendered `'%-.64T'` or the template verbatim `'% -.64T'`; the conversions `s`, `T`, `d`, `u`, `lu`,
     * `llu`, `M` and `` `s `` with any flags, width or precision; audit ZFG-I1). Only a whole token counts: a `%` inside
     * the echoed duplicate value (a tenant id such as `my%20shop`) is data, not a placeholder (audit ZFM-L1).
     */
    private const UNFILLED_PLACEHOLDER = '/[\'"`´‘’“”«»「」][ \x{A0}]*%[- +#0]*\d*(?:\.\d+)?(?:l{0,2}u|[sTdM]|`s)[ \x{A0}]*[\'"`´‘’“”«»「」]/u';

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
        $this->numberKey = $this->isNumberKey($previous, $this->driverMessage($previous));
    }

    /**
     * Whether the refused key is a number key, decided without the words of the server's language (`lc_messages`).
     * The SQLSTATE comes from the driver's structured data (or the `SQLSTATE[…]` prefix PDO writes), and only the
     * constraint name is matched, never the duplicated values the message may also hold (a caller-chosen
     * `Idempotency-Key` such as `invoice_number_uniq` is a value: audit ZEV-v-I1):
     *
     * - 23505 (PostgreSQL): the first line of the message holds the constraint name, whatever its language and
     *   quoting; the values are only in the `DETAIL:` line after it, which is never read.
     * - SQLite (not localised): the column list after `UNIQUE constraint failed:`.
     * - otherwise (MySQL / MariaDB, SQLSTATE 23000; any other reported state is never a number key): the key name is the last quoted token, whatever the words before or after
     *   it (cs, sk, hu and ja put words after it: audit ZFA-I1), and it must be the whole token, anchored. MariaDB's
     *   Swahili message is broken (an unfilled `%-.64T` placeholder, and the value in the key slot): there the slot
     *   cannot be trusted, so the key is never a number key (fail-safe, as ZEX-I1; audit ZFA-I2).
     */
    private function isNumberKey(Throwable $failure, string $message): bool
    {
        $text = trim($message);
        if (preg_match('/\ASQLSTATE\[(\w{5})\]:\s*(?:[^:\d\r\n]*:\s*\d+\s+)?/', $text, $m) === 1) {
            $text  = substr($text, strlen($m[0]));
            $state = $m[1];
        } else {
            $state = $this->sqlState($failure);
        }
        if (preg_match('/\AUNIQUE constraint failed: ([^\r\n]*)/', $text, $m) === 1) {
            return preg_match(self::NUMBER_COLUMNS, trim($m[1])) === 1;
        }
        if ($state === '23505') {
            return preg_match(self::NUMBER_NAME, (string) strtok($text, "\n")) === 1;
        }

        // Audit ZFG-I2: MySQL / MariaDB report SQLSTATE 23000; any other reported state is not read (fail-safe). An
        // exception without a state (a bare message) is still read by its message.
        if ($state !== null && $state !== '23000') {
            return false;
        }

        if (preg_match(self::UNFILLED_PLACEHOLDER, $text) === 1 || preg_match(self::LAST_QUOTED, $text, $m) !== 1) {
            return false;
        }

        return preg_match(self::NUMBER_KEY_NAME, trim($m[1])) === 1;
    }

    /**
     * The SQLSTATE the driver reported (a driver exception's `getSQLState()` or PDO's `errorInfo`), or null.
     */
    private function sqlState(Throwable $failure): ?string
    {
        for ($e = $failure; $e instanceof Throwable; $e = $e->getPrevious()) {
            // A DBAL driver exception (duck-typed: the application layer does not depend on Doctrine) or PDO's.
            $state = $e instanceof PDOException ? ($e->errorInfo[0] ?? null) : (method_exists($e, 'getSQLState') ? $e->getSQLState() : null);
            if (is_string($state) && $state !== '') {
                return $state;
            }
        }

        return null;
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
