<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function array_key_exists;
use function array_keys;

/**
 * An ISO 4217 currency and its minor-unit exponent, from a bundled table (`Currency::of('JPY')->exponent === 0`).
 * Unknown codes are refused.
 */
final readonly class Currency
{
    /** Exponents that are not 2. */
    private const EXPONENTS = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0,
        'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
    ];

    /** Codes with two decimals. */
    private const TWO = [
        'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN', 'BMD', 'BND',
        'BOB', 'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHF', 'CNY', 'COP', 'CRC', 'CUP', 'CVE', 'CZK',
        'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GHS', 'GIP', 'GMD', 'GTQ', 'GYD',
        'HKD', 'HNL', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IRR', 'JMD', 'KES', 'KGS', 'KHR', 'KYD', 'KZT', 'LAK', 'LBP',
        'LKR', 'LRD', 'LSL', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK', 'MXN', 'MYR',
        'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'QAR', 'RON', 'RSD',
        'RUB', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE', 'SOS', 'SRD', 'SSP', 'STN', 'SYP', 'SZL', 'THB',
        'TJS', 'TMT', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'USD', 'UYU', 'UZS', 'VES', 'WST', 'XCD', 'YER', 'ZAR',
        'ZMW', 'ZWL',
    ];

    private function __construct(public string $code, public int $exponent)
    {
    }

    /**
     * The currency of an ISO 4217 code (upper case).
     *
     * @throws InvalidArgumentException an unknown code
     */
    public static function of(string $code): self
    {
        if (array_key_exists($code, self::EXPONENTS)) {
            return new self($code, self::EXPONENTS[$code]);
        }
        foreach (self::TWO as $known) {
            if ($known === $code) {
                return new self($code, 2);
            }
        }

        throw new InvalidArgumentException('Unknown ISO 4217 currency code.');
    }

    /**
     * Whether the code is known.
     */
    public static function isKnown(string $code): bool
    {
        try {
            self::of($code);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Every known code.
     *
     * @return list<string>
     */
    public static function codes(): array
    {
        return [...self::TWO, ...array_keys(self::EXPONENTS)];
    }

    /**
     * Whether both are the same currency.
     */
    public function equals(self $other): bool
    {
        return $this->code === $other->code;
    }
}
