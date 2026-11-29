<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Numbering;

use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceNumber;

use function array_keys;
use function max;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function str_pad;
use function strlen;
use function substr;

use const PREG_SET_ORDER;
use const STR_PAD_LEFT;

/**
 * Invoice number formats (contract §9, the rules of the house quote numbering): tokens `{YYYY}`, `{YY}`, `{MM}` (of
 * the issue date in the tenant's zone) and exactly one counter `{NUM}` / `{NUM:n}` (zero-padded to n, 1 ≤ n ≤ 10; a
 * wider value is written in full), literals `[A-Za-z0-9/._-]`; `{MM}` needs a year token; the longest rendering (the
 * counter at max(n, 10) digits) is at most 60 characters. The counter's scope (the period key) is the rendering with
 * the counter replaced by `#`: a year token resets yearly, year and month monthly, a new format starts a new scope.
 * Used by the configuration tree at compile time and by the issue unit at run time. Stateless.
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
            if ($token === 'YYYY' || $token === 'YY') {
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
    public static function scope(string $format, DateImmutable $date): string
    {
        return self::fill($format, $date, '#');
    }

    /**
     * The number of a valid format on `$date` for counter value `$value`.
     */
    public static function render(string $format, DateImmutable $date, int $value): string
    {
        return self::fill($format, $date, null, $value);
    }

    /**
     * The allocated number of a valid format on `$date` for counter value `$value` in series `$seriesKey`.
     */
    public static function number(string $format, DateImmutable $date, int $value, string $seriesKey): InvoiceNumber
    {
        return new InvoiceNumber(self::render($format, $date, $value), $seriesKey, self::scope($format, $date), $value);
    }

    private static function fill(string $format, DateImmutable $date, ?string $counter, int $value = 0): string
    {
        return (string) preg_replace_callback('/\{(YYYY|YY|MM|NUM(?::([0-9]{1,3}))?)\}/', static fn (array $m): string => match ($m[1]) {
            'YYYY'  => substr($date->value, 0, 4),
            'YY'    => substr($date->value, 2, 2),
            'MM'    => substr($date->value, 5, 2),
            default => $counter ?? str_pad((string) $value, (int) ($m[2] ?? '1'), '0', STR_PAD_LEFT),
        }, $format);
    }
}
