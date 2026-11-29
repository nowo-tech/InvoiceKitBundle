<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Application\Port\IdGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Ids of new rows: canonical lower-case UUIDv7 (Symfony Uid). Stateless.
 */
final readonly class UuidV7Generator implements IdGeneratorInterface
{
    /**
     * {@inheritDoc}
     */
    public function next(): string
    {
        return Uuid::v7()->toRfc4122();
    }
}
