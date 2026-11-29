<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;
use Normalizer;

use function class_exists;
use function is_string;
use function mb_check_encoding;
use function mb_strlen;
use function mb_strtolower;
use function preg_match;
use function trim;

/**
 * Text rules shared by the value objects: valid UTF-8, a maximum length in characters, no control characters (one
 * line), or no control characters but line breaks and tabs (multi-line). Stateless.
 *
 * @internal
 */
final class Text
{
    /**
     * The longest e-mail key ({@see self::emailKey()}) of an address {@see self::isEmail()} accepts: NFC can turn one
     * code point into three, and lower-casing can turn one into two (`İ` → `i̇`), never both on the same one, so 3 × 254.
     * The length of the `customer_email_key` column.
     */
    public const EMAIL_KEY_LENGTH = 762;

    /**
     * Whether `$value` is one line of 1 to `$max` characters (not blank).
     */
    public static function isLine(string $value, int $max): bool
    {
        return trim($value) !== '' && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= $max && preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $value) !== 1;
    }

    /**
     * Whether `$value` is a text of at most `$max` characters (line breaks and tabs allowed, empty allowed).
     */
    public static function isText(string $value, int $max): bool
    {
        return mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= $max && preg_match('/[^\P{Cc}\n\r\t]|[\p{Cf}]/u', $value) !== 1;
    }

    /**
     * `$value` when it is one line of 1 to `$max` characters.
     *
     * @throws InvalidArgumentException
     */
    public static function line(string $value, int $max, string $what): string
    {
        if (!self::isLine($value, $max)) {
            throw new InvalidArgumentException($what . ' must be one line of 1 to ' . $max . ' characters.');
        }

        return $value;
    }

    /**
     * `$value` when null or one line of 1 to `$max` characters.
     *
     * @throws InvalidArgumentException
     */
    public static function optionalLine(?string $value, int $max, string $what): ?string
    {
        return $value === null ? null : self::line($value, $max, $what);
    }

    /**
     * `$value` when null or a text of at most `$max` characters.
     *
     * @throws InvalidArgumentException
     */
    public static function optionalText(?string $value, int $max, string $what): ?string
    {
        if ($value !== null && !self::isText($value, $max)) {
            throw new InvalidArgumentException($what . ' must be a text of at most ' . $max . ' characters.');
        }

        return $value;
    }

    /**
     * Whether `$value` is an ISO 3166-1 alpha-2 code (upper case).
     */
    public static function isCountry(string $value): bool
    {
        return preg_match('/\A[A-Z]{2}\z/D', $value) === 1;
    }

    /**
     * Whether `$value` looks like an e-mail address (one `@`, a dot in the domain, no spaces; at most 254 characters).
     */
    public static function isEmail(string $value): bool
    {
        return mb_strlen($value, 'UTF-8') <= 254 && preg_match('/\A[^@\s\p{Cc}]{1,64}@[^@\s\p{Cc}.]+(\.[^@\s\p{Cc}.]+)+\z/Du', $value) === 1;
    }

    /**
     * The key an e-mail address is compared by (GDPR export and erasure): NFC-normalised when the intl extension is
     * there (so an NFC and an NFD spelling match), lower-cased with `mb_strtolower`, normalised again (lower-casing can
     * leave a string that is not NFC). At most {@see self::EMAIL_KEY_LENGTH} characters for an address `isEmail()`
     * accepts.
     */
    public static function emailKey(string $email): string
    {
        return self::nfc(mb_strtolower(self::nfc($email), 'UTF-8'));
    }

    /**
     * `$value` in NFC, or as is without intl (or when it cannot be normalised: invalid UTF-8).
     */
    private static function nfc(string $value): string
    {
        $normalised = class_exists(Normalizer::class) ? Normalizer::normalize($value, Normalizer::FORM_C) : false;

        return is_string($normalised) ? $normalised : $value;
    }
}
