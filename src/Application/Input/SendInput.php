<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Input;

use Nowo\InvoiceKitBundle\Application\DeliveryServiceInterface;

/**
 * A send (FR-012): 1 to 10 recipients, and optionally the subject and body (else the tenant's template, else the kit's
 * translated default) and the e-mail locale.
 *
 * @see DeliveryServiceInterface
 */
final readonly class SendInput
{
    /**
     * @param list<string> $recipients
     */
    public function __construct(public array $recipients, public ?string $subject = null, public ?string $body = null, public ?string $locale = null)
    {
    }
}
