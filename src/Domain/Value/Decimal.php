<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function intdiv;
use function ltrim;
use function preg_match;
use function rtrim;
use function str_pad;
use function strlen;
use function substr;

use const PHP_INT_MAX;
use const STR_PAD_LEFT;
use const STR_PAD_RIGHT;

/**
 * Parsing and printing of fixed-point decimals stored as integers (no float): `"1.5"` with scale 4 ⇒ `15000`.
 *
 * @internal
 */
final class Decimal
{
    /**
     * The integer of a decimal string (`-?\d+(\.\d+)?`, at most `$maxDecimals` decimals) scaled by 10^`$scale`.
     *
     * @throws InvalidArgumentException malformed, too many decimals or too large
     */
    public static function parse(string $value, int $scale, ?int $maxDecimals = null): int
    {
        if (preg_match('/\A(-?)(\d{1,15})(?:\.(\d+))?\z/D', $value, $m) !== 1) {
            throw new InvalidArgumentException('A decimal number is digits with an optional dot and decimals.');
        }
        $decimals = $m[3] ?? '';
        if (strlen($decimals) > ($maxDecimals ?? $scale)) {
            throw new InvalidArgumentException('Too many decimals.');
        }
        $digits = ltrim($m[2] . str_pad($decimals, $scale, '0', STR_PAD_RIGHT), '0');
        if (strlen($digits) > 18) {
            throw new InvalidArgumentException('The number is too large.');
        }
        $int = (int) ($digits === '' ? '0' : $digits);

        return $m[1] === '-' ? -$int : $int;
    }

    /**
     * The decimal string of an integer scaled by 10^`$scale`, without trailing zero decimals (`15000`, 4 ⇒ `1.5`).
     */
    public static function format(int $scaled, int $scale): string
    {
        $sign = $scaled < 0 ? '-' : '';
        $abs  = $scaled < 0 ? ($scaled === -PHP_INT_MAX - 1 ? PHP_INT_MAX : -$scaled) : $scaled;
        $unit = 10 ** $scale;
        $frac = rtrim(str_pad((string) ($abs % $unit), $scale, '0', STR_PAD_LEFT), '0');

        return $sign . intdiv($abs, $unit) . ($frac === '' ? '' : '.' . substr($frac, 0, $scale));
    }
}
