<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Numbering\NumberFormat;

use function implode;
use function preg_match;

/**
 * A numbering series of a tenant for one document type (contract §4, §9; D-20261129-24): a key (1 – 32 of `a-z0-9_-`,
 * letter first), a label (one line of 1 – 100 characters, snapshotted on the invoice) and a number format (the rules of
 * {@see NumberFormat}). Each (tenant, type, series, period) has its own kit-owned counter.
 */
final readonly class InvoiceSeries
{
    /** A key. */
    public const KEY_PATTERN = '/\A[a-z][a-z0-9_-]{0,31}\z/D';

    /** The key of the kit's default series of each type. */
    public const DEFAULT_KEY = 'default';

    /**
     * @throws InvalidArgumentException a malformed key, label or format
     */
    public function __construct(public DocumentType $type, public string $key, public string $label, public string $format)
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('A series key is 1 to 32 characters of a-z, 0-9, "_" or "-", starting with a letter.');
        }
        Text::line($label, 100, 'A series label');
        $violations = NumberFormat::validate($format);
        if ($violations !== []) {
            throw new InvalidArgumentException('Invalid number format: ' . implode(', ', $violations) . '.');
        }
    }
}
