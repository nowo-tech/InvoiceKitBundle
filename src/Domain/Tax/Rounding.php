<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Tax;

use Nowo\InvoiceKitBundle\Domain\Exception\AmountOverflowException;

use function intdiv;

use const PHP_INT_MAX;

/**
 * Exact integer arithmetic of the tax engine (contract §12): `round(a × b / d)` with rounding half away from zero
 * (Q-IK-6, "half up" on the magnitude, so negated inputs give exactly negated outputs), without float and without
 * overflowing (a result or an intermediate product beyond the 64-bit range throws {@see AmountOverflowException}).
 * Stateless.
 */
final class Rounding
{
    /**
     * `round(a × b / d)`, half away from zero; `$d` > 0.
     *
     * @throws AmountOverflowException
     */
    public static function mulDiv(int $a, int $b, int $d): int
    {
        if ($d <= 0 || $a === -PHP_INT_MAX - 1 || $b === -PHP_INT_MAX - 1) {
            throw new AmountOverflowException();
        }
        $negative = ($a < 0) !== ($b < 0);
        $a        = $a < 0 ? -$a : $a;
        $b        = $b < 0 ? -$b : $b;
        // a × b / d = q × b + r × b / d, with q = a div d and r = a mod d (r < d).
        $q = intdiv($a, $d);
        $r = $a % $d;
        if ($b !== 0 && ($q > intdiv(PHP_INT_MAX, $b) || $r > intdiv(PHP_INT_MAX, $b))) {
            throw new AmountOverflowException();
        }
        $whole = $q * $b;
        $rest  = $r * $b;
        $add   = intdiv($rest, $d);
        $left  = $rest % $d;
        if ($left >= $d - $left) {
            ++$add; // half or more: away from zero
        }
        if ($whole > PHP_INT_MAX - $add) {
            throw new AmountOverflowException();
        }
        $result = $whole + $add;

        return $negative ? -$result : $result;
    }

    /**
     * `a × b`, refusing an overflow.
     *
     * @throws AmountOverflowException
     */
    public static function mul(int $a, int $b): int
    {
        if ($a === -PHP_INT_MAX - 1 || $b === -PHP_INT_MAX - 1) {
            throw new AmountOverflowException();
        }
        $absA = $a < 0 ? -$a : $a;
        $absB = $b < 0 ? -$b : $b;
        if ($absB !== 0 && $absA > intdiv(PHP_INT_MAX, $absB)) {
            throw new AmountOverflowException();
        }

        return $a * $b;
    }

    /**
     * `a + b`, refusing an overflow.
     *
     * @throws AmountOverflowException
     */
    public static function add(int $a, int $b): int
    {
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < -PHP_INT_MAX - $b)) {
            throw new AmountOverflowException();
        }

        return $a + $b;
    }
}
