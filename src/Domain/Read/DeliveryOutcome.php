<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Read;

/**
 * The outcome of a send: the invoice, its number, the number of recipients and the mail sender's reference.
 */
final readonly class DeliveryOutcome
{
    /**
     * Wires the outcome.
     */
    public function __construct(public string $invoiceId, public string $number, public int $recipientCount, public ?string $mailRef)
    {
    }
}
