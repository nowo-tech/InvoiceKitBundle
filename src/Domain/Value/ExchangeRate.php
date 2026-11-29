<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function in_array;

/**
 * Units of a currency per euro on a date (Q-IK-11 / Q-IK-12), stored as an integer with six decimals (`e6`):
 * 1.0842 USD per EUR ⇒ `1084200`. Source `ecb` (the host's provider) or `manual` (typed on the draft).
 */
final readonly class ExchangeRate
{
    /** Sources. */
    public const SOURCES = ['ecb', 'manual'];

    /**
     * @throws InvalidArgumentException a rate ≤ 0, the euro itself or an unknown source
     */
    public function __construct(public Currency $currency, public int $perEurE6, public DateImmutable $date, public string $source = 'manual')
    {
        if ($perEurE6 <= 0 || $currency->code === 'EUR' || !in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('An exchange rate is a positive number of units of a non-euro currency per euro, from ecb or manual.');
        }
    }

    /**
     * The rate of a decimal string (at most 6 decimals).
     *
     * @throws InvalidArgumentException
     */
    public static function fromDecimal(Currency $currency, string $perEur, DateImmutable $date, string $source = 'manual'): self
    {
        return new self($currency, Decimal::parse($perEur, 6), $date, $source);
    }

    /**
     * The decimal string (`1.0842`).
     */
    public function decimal(): string
    {
        return Decimal::format($this->perEurE6, 6);
    }
}
