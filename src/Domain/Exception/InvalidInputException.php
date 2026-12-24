<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use RuntimeException;

/**
 * Invalid input (422): field → translation key of the problem (`lines.2.quantity` → `error.quantity`). `INPUT_001` by
 * default, `INV_004` for an unknown or unavailable series, `INV_014` – `INV_016` for the block B refusals (rectification limit,
 * not rectifiable, VIES answer changed at the issue).
 */
final class InvalidInputException extends RuntimeException
{
    /** Generic invalid input. */
    public const INPUT = 'INPUT_001';

    /** Unknown or unavailable series. */
    public const SERIES = 'INV_004';

    /**
     * The rectifying invoices of an original would exceed it (block B, FR-021): per currency,
     * `abs(Σ issued rectifying totals) ≤ original total`, checked under the original's row lock.
     */
    public const RECTIFICATION_LIMIT = 'INV_014';

    /** The document cannot be rectified: a rectifying invoice (refused in v1, owner decision 2026-12-24) or a pro-forma. */
    public const NOT_RECTIFIABLE = 'INV_015';

    /**
     * The VIES answer at the issue changes the draft's tax scenario (reverse charge ⇄ domestic VAT): the totals would
     * change without the user seeing them. Save the draft again (re-priced on the new answer) or confirm the reverse
     * charge (`IssueOptions::$confirmViesFailure`, audited `invoice.vies_overridden`).
     */
    public const VIES_CHANGED = 'INV_016';

    /**
     * @param array<string, string> $errors field => translation key
     */
    public function __construct(public readonly array $errors, public readonly string $inputCode = self::INPUT)
    {
        parent::__construct('Invalid input.');
    }

    /**
     * One field error.
     */
    public static function field(string $field, string $key, string $code = self::INPUT): self
    {
        return new self([$field => $key], $code);
    }
}
