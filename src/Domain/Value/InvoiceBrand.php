<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;
use function strlen;

/**
 * The brand printed on a tenant's documents: a name, an optional logo `data:` URI (PNG / JPEG / GIF / WebP, ≤ 512 KiB;
 * the closed PDF runner loads nothing remote) and two colours (`#rrggbb`).
 */
final readonly class InvoiceBrand
{
    /**
     * @throws InvalidArgumentException a field out of its rule
     */
    public function __construct(public string $name, public ?string $logoDataUri = null, public string $primaryColor = '#1f2937', public string $textColor = '#111827')
    {
        Text::line($name, 200, 'A brand name');
        if ($logoDataUri !== null && (strlen($logoDataUri) > IssuerProfile::MAX_LOGO || preg_match('#\Adata:image/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+\z#D', $logoDataUri) !== 1)) {
            throw new InvalidArgumentException('A logo is a PNG, JPEG, GIF or WebP data URI of at most 512 KiB.');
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
