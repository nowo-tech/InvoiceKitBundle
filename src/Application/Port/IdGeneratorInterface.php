<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Port;

/**
 * Makes the ids of new rows (canonical lower-case UUIDv7; Symfony Uid in Infrastructure).
 */
interface IdGeneratorInterface
{
    /**
     * A new id.
     */
    public function next(): string;
}
