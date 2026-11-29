<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Input;

use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;

/**
 * The issuer data for the kit's storage. `$keepIban`: keep the stored (sealed) IBAN when the form leaves it empty (the
 * page never shows it in clear).
 */
final readonly class IssuerInput
{
    /**
     * Wires the input.
     */
    public function __construct(public IssuerProfile $profile, public bool $keepIban = true)
    {
    }
}
