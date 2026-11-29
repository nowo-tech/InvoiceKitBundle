<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Tax;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxIdKind;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxIdValidatorInterface;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TaxIdCheck;

use function in_array;
use function intdiv;
use function preg_match;
use function str_starts_with;
use function strlen;
use function strtr;
use function substr;

/**
 * The bundled tax id validator (FR-003; pure, a host's shared validator may delegate to it): Spanish NIF / NIE / CIF with
 * their control characters, EU VAT numbers by their format per country (with or without the country prefix; the VIES
 * check is block B), free text elsewhere. Stateless.
 */
final class BuiltInTaxIdValidator implements InvoiceTaxIdValidatorInterface
{
    /** NIF / NIE control letters. */
    private const LETTERS = 'TRWAGMYFPDXBNJZSQVHLCKE';

    /** EU VAT number formats without the prefix (ISO country => pattern; Greece is EL in VAT numbers). */
    private const VAT = [
        'AT' => 'U\d{8}', 'BE' => '[01]\d{9}', 'BG' => '\d{9,10}', 'CY' => '\d{8}[A-Z]', 'CZ' => '\d{8,10}', 'DE' => '\d{9}',
        'DK' => '\d{8}', 'EE' => '\d{9}', 'FI' => '\d{8}', 'FR' => '[0-9A-HJ-NP-Z]{2}\d{9}', 'GR' => '\d{9}', 'HR' => '\d{11}',
        'HU' => '\d{8}', 'IE' => '\d{7}[A-W][A-I]?|\d[A-Z+*]\d{5}[A-W]', 'IT' => '\d{11}', 'LT' => '\d{9}|\d{12}', 'LU' => '\d{8}',
        'LV' => '\d{11}', 'MT' => '\d{8}', 'NL' => '\d{9}B\d{2}', 'PL' => '\d{10}', 'PT' => '\d{9}', 'RO' => '\d{2,10}',
        'SE' => '\d{12}', 'SI' => '\d{8}', 'SK' => '\d{10}',
    ];

    /**
     * {@inheritDoc}
     */
    public function validate(string $value, string $country): TaxIdCheck
    {
        try {
            $key = TaxId::keyOf($value);
            if ($country === 'ES') {
                $local = strlen($key) === 11 && str_starts_with($key, 'ES') ? substr($key, 2) : $key;

                return $this->spanish($value, $local);
            }
            if (isset(self::VAT[$country])) {
                $prefix = $country === 'GR' ? 'EL' : $country;
                $local  = str_starts_with($key, $prefix) ? substr($key, 2) : $key;
                if (preg_match('/\A(?:' . self::VAT[$country] . ')\z/D', $local) !== 1) {
                    return new TaxIdCheck(false, null, 'error.tax_id_format');
                }

                return new TaxIdCheck(true, new TaxId($value, $country, TaxIdKind::EuVat));
            }

            return new TaxIdCheck(true, new TaxId($value, $country, TaxIdKind::Other));
        } catch (InvalidArgumentException) {
            return new TaxIdCheck(false, null, 'error.tax_id_format');
        }
    }

    private function spanish(string $value, string $key): TaxIdCheck
    {
        if (preg_match('/\A([0-9]{8})([A-Z])\z/D', $key, $m) === 1) {
            return $m[2] === self::LETTERS[(int) $m[1] % 23] ? new TaxIdCheck(true, new TaxId($value, 'ES', TaxIdKind::EsNif)) : new TaxIdCheck(false, null, 'error.tax_id_checksum');
        }
        if (preg_match('/\A([XYZ])([0-9]{7})([A-Z])\z/D', $key, $m) === 1) {
            $number = (int) (strtr($m[1], 'XYZ', '012') . $m[2]);

            return $m[3] === self::LETTERS[$number % 23] ? new TaxIdCheck(true, new TaxId($value, 'ES', TaxIdKind::EsNie)) : new TaxIdCheck(false, null, 'error.tax_id_checksum');
        }
        if (preg_match('/\A([ABCDEFGHJNPQRSUVW])([0-9]{7})([0-9A-J])\z/D', $key, $m) === 1) {
            return self::cifControl($m[1], $m[2], $m[3]) ? new TaxIdCheck(true, new TaxId($value, 'ES', TaxIdKind::EsCif)) : new TaxIdCheck(false, null, 'error.tax_id_checksum');
        }

        return new TaxIdCheck(false, null, 'error.tax_id_format');
    }

    private static function cifControl(string $letter, string $digits, string $control): bool
    {
        $sum = 0;
        for ($i = 0; $i < 7; ++$i) {
            $digit = (int) $digits[$i];
            if ($i % 2 === 0) {
                $double = $digit * 2;
                $sum += intdiv($double, 10) + $double % 10;
            } else {
                $sum += $digit;
            }
        }
        $check      = (10 - $sum % 10) % 10;
        $asLetter   = 'JABCDEFGHI'[$check];
        $asDigit    = (string) $check;
        $letterOnly = in_array($letter, ['P', 'Q', 'R', 'S', 'N', 'W'], true);
        $digitOnly  = in_array($letter, ['A', 'B', 'E', 'H'], true);

        return match (true) {
            $letterOnly => $control === $asLetter,
            $digitOnly  => $control === $asDigit,
            default     => $control === $asLetter || $control === $asDigit,
        };
    }
}
