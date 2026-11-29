<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

/**
 * A postal address: up to two lines (≤ 200), postal code (≤ 20), city (≤ 100), region (≤ 100) and the country
 * (ISO 3166-1 alpha-2, required).
 */
final readonly class PostalAddress
{
    /**
     * @throws InvalidArgumentException a field out of its rule
     */
    public function __construct(
        public string $country,
        public ?string $line1 = null,
        public ?string $line2 = null,
        public ?string $postalCode = null,
        public ?string $city = null,
        public ?string $region = null,
    ) {
        if (!Text::isCountry($country)) {
            throw new InvalidArgumentException('A country is an ISO 3166-1 alpha-2 code.');
        }
        Text::optionalLine($line1, 200, 'An address line');
        Text::optionalLine($line2, 200, 'An address line');
        Text::optionalLine($postalCode, 20, 'A postal code');
        Text::optionalLine($city, 100, 'A city');
        Text::optionalLine($region, 100, 'A region');
    }

    /**
     * Whether the street line, postal code and city are present (an issuer's address is complete).
     */
    public function isComplete(): bool
    {
        return $this->line1 !== null && $this->postalCode !== null && $this->city !== null;
    }
}
