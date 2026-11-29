<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

use DateTimeImmutable;

/**
 * One recorded send of an invoice.
 */
final readonly class DeliveryView
{
    /**
     * @param list<string> $recipients
     */
    public function __construct(public string $kind, public DateTimeImmutable $sentAt, public array $recipients, public ?string $actorId)
    {
    }
}
