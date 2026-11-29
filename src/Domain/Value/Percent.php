<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

/**
 * A percentage in ten-thousandths of a percent (`e4`): 21 % = `210000`, 5.2 % = `52000`, 0.5 % = `5000`; 0 – 100 %.
 */
final readonly class Percent
{
    /** 100 %. */
    public const HUNDRED = 1_000_000;

    /**
     * @throws InvalidArgumentException below 0 or above 100 %
     */
    public function __construct(public int $e4)
    {
        if ($e4 < 0 || $e4 > self::HUNDRED) {
            throw new InvalidArgumentException('A percentage is between 0 and 100.');
        }
    }

    /**
     * The percentage of a decimal string (`"21"`, `"5.2"`; at most 4 decimals).
     *
     * @throws InvalidArgumentException
     */
    public static function fromDecimal(string $value): self
    {
        return new self(Decimal::parse($value, 4));
    }

    /**
     * The decimal string (`21`, `5.2`).
     */
    public function decimal(): string
    {
        return Decimal::format($this->e4, 4);
    }
}
