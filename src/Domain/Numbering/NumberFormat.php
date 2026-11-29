<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Numbering;

use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceNumber;

use function array_keys;
use function count;
use function ctype_digit;
use function max;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function str_pad;
use function str_split;
use function strlen;
use function strtoupper;
use function substr;

use const PREG_SET_ORDER;
use const STR_PAD_LEFT;

/**
 * Invoice number formats (contract §9, the rules of the house quote numbering): tokens `{YYYY}`, `{YY}`, `{MM}` (of
 * the issue date in the tenant's zone), `{SERIES}` (the series key upper-cased) and exactly one counter `{NUM}` / `{NUM:n}` (zero-padded to n, 1 ≤ n ≤ 10; a
 * wider value is written in full), literals `[A-Za-z0-9/._-]`; `{MM}` needs a year token; the longest rendering (the
 * counter at max(n, 10) digits) is at most 60 characters. The counter's scope (the period key) is the rendering with
 * the counter replaced by `#`: a year token resets yearly, year and month monthly, a new format starts a new scope.
 * Numbers are unique per tenant across document types and series: {@see self::overlaps()} tells whether two formats can
 * ever render the same number (host catalogues use it to refuse overlapping series). Used by the configuration tree at
 * compile time and by the issue unit at run time. Stateless.
 */
final class NumberFormat
{
    /** Longest number. */
    public const MAX = 60;

    /** One token or one run of literals. */
    private const PIECE = '/\{([^}]*)\}|([A-Za-z0-9\/._-]+)|(.)/s';

    /**
     * The violations of `$format` (translation keys), empty when valid.
     *
     * @return list<string>
     */
    public static function validate(string $format): array
    {
        $violations = [];
        $counters   = 0;
        $year       = false;
        $month      = false;
        $length     = 0;
        preg_match_all(self::PIECE, $format, $pieces, PREG_SET_ORDER);
        foreach ($pieces as $piece) {
            if (($piece[3] ?? '') !== '') {
                $violations['error.number_format_chars'] = true;
                continue;
            }
            if (($piece[2] ?? '') !== '') {
                $length += strlen($piece[2]);
                continue;
            }
            $token = $piece[1] ?? '';
            if ($token === 'SERIES') {
                $length += 32;
            } elseif ($token === 'YYYY' || $token === 'YY') {
                $year = true;
                $length += strlen($token);
            } elseif ($token === 'MM') {
                $month = true;
                $length += 2;
            } elseif (preg_match('/\ANUM(?::([0-9]{1,3}))?\z/D', $token, $m) === 1) {
                ++$counters;
                $width = (int) ($m[1] ?? '1');
                if ($width < 1 || $width > 10) {
                    $violations['error.number_format_padding'] = true;
                }
                $length += max($width, 10);
            } else {
                $violations['error.number_format_token'] = true;
            }
        }
        if ($counters !== 1) {
            $violations['error.number_format_counter'] = true;
        }
        if ($month && !$year) {
            $violations['error.number_format_month'] = true;
        }
        if ($length > self::MAX) {
            $violations['error.number_format_too_long'] = true;
        }

        return array_keys($violations);
    }

    /**
     * The counter's scope of a valid format on `$date`: the rendering with the counter replaced by `#`.
     */
    public static function scope(string $format, DateImmutable $date, string $seriesKey = ''): string
    {
        return self::fill($format, $date, '#', 0, $seriesKey);
    }

    /**
     * The number of a valid format on `$date` for counter value `$value`.
     */
    public static function render(string $format, DateImmutable $date, int $value, string $seriesKey = ''): string
    {
        return self::fill($format, $date, null, $value, $seriesKey);
    }

    /**
     * The allocated number of a valid format on `$date` for counter value `$value` in series `$seriesKey`.
     */
    public static function number(string $format, DateImmutable $date, int $value, string $seriesKey): InvoiceNumber
    {
        return new InvoiceNumber(self::render($format, $date, $value, $seriesKey), $seriesKey, self::scope($format, $date, $seriesKey), $value);
    }

    private static function fill(string $format, DateImmutable $date, ?string $counter, int $value, string $seriesKey): string
    {
        return (string) preg_replace_callback('/\{(SERIES|YYYY|YY|MM|NUM(?::([0-9]{1,3}))?)\}/', static fn (array $m): string => match ($m[1]) {
            'SERIES' => strtoupper($seriesKey),
            'YYYY'   => substr($date->value, 0, 4),
            'YY'     => substr($date->value, 2, 2),
            'MM'     => substr($date->value, 5, 2),
            default  => $counter ?? str_pad((string) $value, (int) ($m[2] ?? '1'), '0', STR_PAD_LEFT),
        }, $format);
    }

    /**
     * Whether two valid formats (of series `$keyA` and `$keyB`) can render the same number for some date and counter:
     * each format is read as a sequence of literal characters and digit runs (`{YYYY}` 4 digits, `{YY}` / `{MM}` 2,
     * `{NUM:n}` n or more), and the two sequences are intersected.
     */
    public static function overlaps(string $a, string $b, string $keyA = '', string $keyB = ''): bool
    {
        $memo = [];

        return self::meet(self::shape($a, $keyA), 0, 0, self::shape($b, $keyB), 0, 0, $memo);
    }

    /**
     * The elements of a format: [literal character or null for a digit, minimum, maximum] (maximum 20 for a counter).
     *
     * @return list<array{0: ?string, 1: int, 2: int}>
     */
    private static function shape(string $format, string $seriesKey): array
    {
        $elements = [];
        preg_match_all('/\{(SERIES|YYYY|YY|MM|NUM(?::([0-9]{1,3}))?)\}|(.)/s', $format, $pieces, PREG_SET_ORDER);
        foreach ($pieces as $piece) {
            $token = $piece[1] ?? '';
            if ($token === '') {
                $elements[] = [$piece[3] ?? '', 1, 1];
            } elseif ($token === 'SERIES') {
                foreach (str_split(strtoupper($seriesKey)) as $char) {
                    $elements[] = [$char, 1, 1];
                }
            } else {
                $elements[] = match ($token) {
                    'YYYY'     => [null, 4, 4],
                    'YY', 'MM' => [null, 2, 2],
                    default    => [null, max(1, (int) ($piece[2] ?? '1')), 20],
                };
            }
        }

        return $elements;
    }

    /**
     * Whether the rest of two shapes can match: element `$i` of `$a` with `$ci` characters consumed, element `$j` of
     * `$b` with `$cj` consumed.
     *
     * @param list<array{0: ?string, 1: int, 2: int}> $a
     * @param list<array{0: ?string, 1: int, 2: int}> $b
     * @param array<string, bool> $memo
     */
    private static function meet(array $a, int $i, int $ci, array $b, int $j, int $cj, array &$memo): bool
    {
        $key = $i . ':' . $ci . ':' . $j . ':' . $cj;
        if (isset($memo[$key])) {
            return $memo[$key];
        }
        $memo[$key] = false;
        // Leave a finished element (at least its minimum consumed) without consuming a character.
        if ($i < count($a) && $ci >= $a[$i][1] && self::meet($a, $i + 1, 0, $b, $j, $cj, $memo)) {
            return $memo[$key] = true;
        }
        if ($j < count($b) && $cj >= $b[$j][1] && self::meet($a, $i, $ci, $b, $j + 1, 0, $memo)) {
            return $memo[$key] = true;
        }
        if ($i === count($a) && $j === count($b)) {
            return $memo[$key] = true;
        }
        if ($i < count($a) && $j < count($b) && $ci < $a[$i][2] && $cj < $b[$j][2]) {
            $x          = $a[$i][0];
            $y          = $b[$j][0];
            $compatible = match (true) {
                $x === null && $y === null => true,
                $x === null                => ctype_digit((string) $y),
                $y === null                => ctype_digit($x),
                default                    => $x === $y,
            };
            if ($compatible && self::meet($a, $i, $ci + 1, $b, $j, $cj + 1, $memo)) {
                return $memo[$key] = true;
            }
        }

        return false;
    }
}
