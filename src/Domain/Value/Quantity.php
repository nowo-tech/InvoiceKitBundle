<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

/**
 * A line quantity in ten-thousandths (`e4`, Q-IK-7): `1.5` ⇒ `15000`. Positive on invoice lines, at most
 * 9 999 999.9999; the kit's editor accepts up to 3 decimals, copies from sources keep 4.
 */
final readonly class Quantity
{
    /** Largest quantity (9 999 999.9999). */
    public const MAX_E4 = 99_999_999_999;

    /**
     * @throws InvalidArgumentException zero, negative or too large
     */
    public function __construct(public int $e4)
    {
        if ($e4 <= 0 || $e4 > self::MAX_E4) {
            throw new InvalidArgumentException('A quantity is greater than 0 and at most 9999999.9999.');
        }
    }

    /**
     * The quantity of a decimal string (at most `$maxDecimals` decimals, 4 by default).
     *
     * @throws InvalidArgumentException
     */
    public static function fromDecimal(string $value, int $maxDecimals = 4): self
    {
        return new self(Decimal::parse($value, 4, $maxDecimals));
    }

    /**
     * The decimal string (`1.5`).
     */
    public function decimal(): string
    {
        return Decimal::format($this->e4, 4);
    }
}
