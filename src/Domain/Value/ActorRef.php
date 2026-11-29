<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

/**
 * An opaque actor id of the host (the person or token acting), with the rules of {@see TenantRef}.
 */
final readonly class ActorRef
{
    /**
     * @throws InvalidArgumentException a malformed id
     */
    public function __construct(public string $value)
    {
        if (!TenantRef::isValid($value)) {
            throw new InvalidArgumentException('An actor id is 1 to 128 bytes of UTF-8 without control characters or edge whitespace.');
        }
    }
}
