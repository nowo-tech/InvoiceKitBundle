<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\Text;

use function ctype_alnum;
use function hash;
use function implode;
use function in_array;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtoupper;
use function substr;
use function substr_replace;

use const PREG_OFFSET_CAPTURE;

/**
 * The input rules of block D shared by the payment and reminder services: the idempotency key, the reference (one
 * line, never a payment card number), the request hash a replay is compared with, the gateway name and the host's
 * *Pay* link. Pure and stateless.
 *
 * @internal
 */
final class PaymentRules
{
    /** An idempotency key: 1 – 128 visible ASCII characters (as the API's `Idempotency-Key`). */
    public const KEY = '/\A[\x21-\x7E]{1,128}\z/D';

    /** A gateway name (`stripe`, `redsys`). */
    public const GATEWAY = '/\A[a-z][a-z0-9_-]{0,31}\z/D';

    /** The largest amount of one payment, in minor units (far below the 64-bit range). */
    public const MAX_AMOUNT = 999_999_999_999_999;

    /**
     * Whether a reference is acceptable: one line of at most `$max` characters without a detected payment card number.
     */
    public static function isReference(string $reference, int $max = 140): bool
    {
        return Text::isLine($reference, $max) && !self::hasCardNumber($reference);
    }

    /**
     * Best-effort detection of a payment card number in a text (a reference holding one is refused; no card data
     * should ever be typed): every run of digits broken only by one or two separators (spaces, no-break spaces, dots,
     * dashes, underscores, slashes) is read as one digit string, valid IBANs are left out first, and each window of 13
     * to 19 digits of it that starts with a known card prefix for its length and passes the Luhn check counts.
     */
    public static function hasCardNumber(string $text): bool
    {
        $text = self::withoutIbans($text);
        preg_match_all('/\d(?:[ .\-_\/\x{00A0}\x{202F}]{0,2}\d)*/u', $text, $runs);
        foreach ($runs[0] as $run) {
            $digits = (string) preg_replace('/\D/', '', $run);
            $length = strlen($digits);
            for ($size = 13; $size <= 19 && $size <= $length; ++$size) {
                for ($start = 0; $start + $size <= $length; ++$start) {
                    $window = substr($digits, $start, $size);
                    if (self::cardPrefix($window) && self::luhn($window)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The SHA-256 of a request's parts: a replay with the same key and another request is refused (`IDEMP_002`).
     *
     * @param list<string> $parts
     */
    public static function requestHash(array $parts): string
    {
        return hash('sha256', implode("\x1F", $parts));
    }

    /**
     * Whether the host's pay link may be shown: an absolute `https://` URL of at most 2048 characters without spaces,
     * control characters or quotes.
     */
    public static function isPayLink(string $url): bool
    {
        return str_starts_with($url, 'https://') && strlen($url) > 8 && strlen($url) <= 2048 && preg_match('/[\s\x00-\x1F\x7F"\'<>\\\\]/', $url) !== 1;
    }

    /**
     * The text with every valid IBAN (letters upper-cased, single spaces allowed between its characters) blanked out:
     * an account number is not a card.
     */
    private static function withoutIbans(string $text): string
    {
        $text = strtoupper(str_replace(["\u{00A0}", "\u{202F}"], ' ', $text));
        preg_match_all('/[A-Z]{2}[0-9]{2}/', $text, $starts, PREG_OFFSET_CAPTURE);
        foreach ($starts[0] as [, $offset]) {
            $compact = '';
            $ends    = [];
            for ($i = $offset, $n = strlen($text); $i < $n && strlen($compact) < 34; ++$i) {
                $c = $text[$i];
                if (ctype_alnum($c)) {
                    $compact .= $c;
                    $ends[strlen($compact)] = $i;
                } elseif ($c !== ' ' || $text[$i - 1] === ' ') {
                    break;
                }
            }
            for ($length = strlen($compact); $length >= 15; --$length) {
                if (Iban::isValid(substr($compact, 0, $length))) {
                    $text = substr_replace($text, str_repeat(' ', $ends[$length] - $offset + 1), $offset, $ends[$length] - $offset + 1);
                    break;
                }
            }
        }

        return $text;
    }

    /**
     * Whether a digit string has the prefix and length of a known card scheme (Visa, Mastercard, American Express,
     * Discover, JCB, Diners Club, UnionPay, Maestro).
     */
    private static function cardPrefix(string $digits): bool
    {
        $length = strlen($digits);
        $two    = (int) substr($digits, 0, 2);
        $four   = (int) substr($digits, 0, 4);

        return match (true) {
            $digits[0] === '4'                                                                                                                                   => in_array($length, [13, 16, 19], true),
            $two >= 51 && $two <= 55, $four >= 2221 && $four <= 2720                                                                                             => $length === 16,
            $two === 34 || $two === 37                                                                                                                           => $length === 15,
            in_array($two, [36, 38, 39], true) || ((int) substr($digits, 0, 3) >= 300 && (int) substr($digits, 0, 3) <= 305)                                     => $length >= 14,
            $four >= 3528 && $four <= 3589, $two === 62, $two === 65, $four === 6011, ((int) substr($digits, 0, 3) >= 644 && (int) substr($digits, 0, 3) <= 649) => $length >= 16,
            $two === 50 || ($two >= 56 && $two <= 69)                                                                                                            => true,
            default                                                                                                                                              => false,
        };
    }

    private static function luhn(string $digits): bool
    {
        $sum    = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; --$i) {
            $d = (int) $digits[$i];
            if ($double) {
                $d *= 2;
                $d -= $d > 9 ? 9 : 0;
            }
            $sum += $d;
            $double = !$double;
        }

        return $sum % 10 === 0;
    }
}
