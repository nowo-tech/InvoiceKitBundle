<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function abs;
use function intdiv;
use function str_pad;

use const STR_PAD_LEFT;

/**
 * An amount in integer minor units of a currency; no float anywhere.
 */
final readonly class Money
{
    /**
     * Wires the amount.
     */
    public function __construct(public int $minor, public Currency $currency)
    {
    }

    /**
     * The sum of two amounts of the same currency.
     *
     * @throws InvalidArgumentException another currency
     */
    public function plus(self $other): self
    {
        if (!$this->currency->equals($other->currency)) {
            throw new InvalidArgumentException('Amounts of different currencies cannot be added.');
        }

        return new self($this->minor + $other->minor, $this->currency);
    }

    /**
     * The amount as a decimal string with the currency's exponent (`1234` EUR ⇒ `12.34`, `-5` ⇒ `-0.05`).
     */
    public function decimal(): string
    {
        return self::format($this->minor, $this->currency->exponent);
    }

    /**
     * Formats integer minor units as a decimal string with `$exponent` decimals.
     */
    public static function format(int $minor, int $exponent): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs  = abs($minor);
        if ($exponent === 0) {
            return $sign . $abs;
        }
        $unit = 10 ** $exponent;

        return $sign . intdiv($abs, $unit) . '.' . str_pad((string) ($abs % $unit), $exponent, '0', STR_PAD_LEFT);
    }
}
