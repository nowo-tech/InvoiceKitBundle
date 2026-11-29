<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;

/**
 * The brand printed on a tenant's documents: a name, an optional logo `data:` URI (PNG or JPEG checked by magic bytes,
 * ≤ 512 KiB; SVG refused; the closed PDF runner loads nothing remote) and two colours (`#rrggbb`).
 */
final readonly class InvoiceBrand
{
    /**
     * @throws InvalidArgumentException a field out of its rule
     */
    public function __construct(public string $name, public ?string $logoDataUri = null, public string $primaryColor = '#1f2937', public string $textColor = '#111827')
    {
        Text::line($name, 200, 'A brand name');
        if ($logoDataUri !== null && !IssuerProfile::isLogo($logoDataUri)) {
            throw new InvalidArgumentException(IssuerProfile::LOGO_RULE);
        }
        foreach ([$primaryColor, $textColor] as $color) {
            if (preg_match('/\A#[0-9a-fA-F]{6}\z/D', $color) !== 1) {
                throw new InvalidArgumentException('A colour is #rrggbb.');
            }
        }
    }

    /**
     * The kit's neutral brand.
     */
    public static function neutral(): self
    {
        return new self('Invoice');
    }
}
