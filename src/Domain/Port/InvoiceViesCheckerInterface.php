<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\ViesResult;

/**
 * Host port (block B, FR-023): the VIES check of an EU business customer's VAT number. Called outside every write unit
 * and lock: when a draft gets (or keeps) an EU business customer of another member state, and again before the issue
 * unit. The host caches the answers (Beacon: 24 h) and limits the calls. `$country` is the customer's VIES
 * member-state code (the ISO 3166-1 alpha-2 country, except `EL` for Greece), `$vatNumber` the number without the
 * country prefix, upper case, no spaces or punctuation. Default: none (every check is `unavailable`).
 */
interface InvoiceViesCheckerInterface
{
    /**
     * The VIES answer for a VAT number; `unavailable` when the service cannot answer (never an exception for that).
     */
    public function check(string $country, string $vatNumber): ViesResult;
}
