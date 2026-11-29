<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function mb_check_encoding;
use function mb_strlen;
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
}
