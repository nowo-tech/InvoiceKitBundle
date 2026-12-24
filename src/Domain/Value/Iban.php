<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function array_key_exists;
use function ord;
use function preg_match;
use function preg_replace;
use function str_repeat;
use function strlen;
use function strtoupper;
use function substr;

/**
 * An IBAN, normalised (upper case, no spaces), checked with the mod-97 rule and the country's length. `masked()`
 * (`ES** **** **** **** **12 3456`) is the only form for logs and lists.
 */
final readonly class Iban
{
    /** IBAN length per country (SEPA and common others). */
    private const LENGTHS = [
        'AD' => 24, 'AE' => 23, 'AT' => 20, 'BE' => 16, 'BG' => 22, 'CH' => 21, 'CY' => 28, 'CZ' => 24, 'DE' => 22,
        'DK' => 18, 'EE' => 20, 'ES' => 24, 'FI' => 18, 'FO' => 18, 'FR' => 27, 'GB' => 22, 'GI' => 23, 'GL' => 18,
        'GR' => 27, 'HR' => 21, 'HU' => 28, 'IE' => 22, 'IS' => 26, 'IT' => 27, 'LI' => 21, 'LT' => 20, 'LU' => 20,
        'LV' => 21, 'MC' => 27, 'MT' => 31, 'NL' => 18, 'NO' => 15, 'PL' => 28, 'PT' => 25, 'RO' => 24, 'SE' => 24,
        'SI' => 19, 'SK' => 24, 'SM' => 27, 'VA' => 22,
    ];

    /** The normalised IBAN. */
    public string $value;

    /**
     * @throws InvalidArgumentException not a valid IBAN
     */
    public function __construct(string $value)
    {
        $normal = strtoupper((string) preg_replace('/\s+/', '', $value));
        if (!self::isValid($normal)) {
            throw new InvalidArgumentException('Not a valid IBAN.');
        }
        $this->value = $normal;
    }

    /**
     * The IBAN length of a listed country code, or null.
     */
    public static function lengthOf(string $country): ?int
    {
        return self::LENGTHS[$country] ?? null;
    }

    /**
     * Whether a normalised IBAN passes the country length and mod-97 checks.
     */
    public static function isValid(string $normal): bool
    {
        if (preg_match('/\A([A-Z]{2})[0-9]{2}[A-Z0-9]{8,30}\z/D', $normal, $m) !== 1) {
            return false;
        }
        if (array_key_exists($m[1], self::LENGTHS) && strlen($normal) !== self::LENGTHS[$m[1]]) {
            return false;
        }
        $moved     = substr($normal, 4) . substr($normal, 0, 4);
        $remainder = 0;
        for ($i = 0, $n = strlen($moved); $i < $n; ++$i) {
            $c      = $moved[$i];
            $digits = $c >= 'A' ? (string) (ord($c) - 55) : $c;
            for ($j = 0, $d = strlen($digits); $j < $d; ++$j) {
                $remainder = ($remainder * 10 + (int) $digits[$j]) % 97;
            }
        }

        return $remainder === 1;
    }

    /**
     * The last four characters.
     */
    public function last4(): string
    {
        return substr($this->value, -4);
    }

    /**
     * The masked IBAN for logs and lists: the country, then `*` but the last six characters, in groups of four.
     */
    public function masked(): string
    {
        $len    = strlen($this->value);
        $masked = substr($this->value, 0, 2) . str_repeat('*', $len - 8) . substr($this->value, -6);

        return $this->group($masked);
    }

    /**
     * The IBAN in groups of four (print form).
     */
    public function formatted(): string
    {
        return $this->group($this->value);
    }

    private function group(string $value): string
    {
        return (string) preg_replace('/(.{4})(?=.)/', '$1 ', $value);
    }
}
