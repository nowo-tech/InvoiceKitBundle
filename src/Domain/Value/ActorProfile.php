<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

/**
 * A person shown on the kit's pages (who created or issued an invoice): the actor id and a display name.
 */
final readonly class ActorProfile
{
    /**
     * Wires the profile.
     */
    public function __construct(public string $id, public string $name)
    {
    }
}
