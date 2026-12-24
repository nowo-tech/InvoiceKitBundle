<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use RuntimeException;

/**
 * Invalid input (422): field → translation key of the problem (`lines.2.quantity` → `error.quantity`). `INPUT_001` by
 * default, `INV_004` for an unknown or unavailable series, `INV_014` – `INV_016` for the block B refusals (rectification limit,
 * not rectifiable, VIES answer changed at the issue), `INV_017` / `INV_018` / `IDEMP_002` for the block D payment refusals
 * (overpayment, refund beyond what was paid, an idempotency key reused for another payment).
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
     * A payment above the outstanding amount (block D, owner decision 2026-12-24): refused, there is no customer
     * credit in v1 (`refundable` only follows a rectifying invoice). Checked under the invoice's row lock.
     */
    public const OVERPAYMENT = 'INV_017';

    /** A refund, or the void of a payment, would leave less than nothing paid (block D). */
    public const REFUND_LIMIT = 'INV_018';

    /**
     * The idempotency key of a payment was already used for another request (another invoice, amount, date, method,
     * reference or origin): block D, the same meaning as the API's `IDEMP_002`.
     */
    public const IDEMPOTENCY_MISMATCH = 'IDEMP_002';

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
