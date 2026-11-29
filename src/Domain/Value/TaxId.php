<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxIdKind;

use function preg_replace;
use function strtoupper;

/**
 * A tax id as typed (≤ 32 characters), its comparison key (upper case, without spaces, dots or dashes), its country
 * (ISO 3166-1 alpha-2, optional) and its kind.
 */
final readonly class TaxId
{
    /** The comparison key. */
    public string $key;

    /**
     * @throws InvalidArgumentException a malformed value or country
     */
    public function __construct(public string $value, public ?string $country = null, public TaxIdKind $kind = TaxIdKind::Other)
    {
        Text::line($value, 32, 'A tax id');
        if ($country !== null && !Text::isCountry($country)) {
            throw new InvalidArgumentException('A country is an ISO 3166-1 alpha-2 code.');
        }
        $key = self::keyOf($value);
        if ($key === '') {
            throw new InvalidArgumentException('A tax id needs letters or digits.');
        }
        $this->key = $key;
    }

    /**
     * The comparison key of a typed value.
     */
    public static function keyOf(string $value): string
    {
        return strtoupper((string) preg_replace('/[\s.\-\/]+/u', '', $value));
    }
}
