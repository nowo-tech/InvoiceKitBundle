<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use Nowo\InvoiceKitBundle\Domain\Value\Text;

use function hash;
use function implode;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_starts_with;
use function strlen;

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
     * Whether a reference is acceptable: one line of at most `$max` characters without a payment card number.
     */
    public static function isReference(string $reference, int $max = 140): bool
    {
        return Text::isLine($reference, $max) && !self::hasCardNumber($reference);
    }

    /**
     * Whether a text holds something that looks like a payment card number: a whole run of 13 to 19 digits (single
     * spaces or dashes between them allowed; a longer run such as an IBAN's is not a card) that passes the Luhn check. Such a reference is refused, so no card data is ever stored.
     */
    public static function hasCardNumber(string $text): bool
    {
        preg_match_all('/(?<!\d)(?<!\d[ -])\d(?:[ -]?\d){12,18}(?![ -]?\d)/', $text, $runs);
        foreach ($runs[0] as $run) {
            if (self::luhn((string) preg_replace('/\D/', '', $run))) {
                return true;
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
