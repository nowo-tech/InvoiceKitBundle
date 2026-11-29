<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

/**
 * Where a call came from: the channel (`web`, `api`, `mcp`, `console`) and, through the API, the token id and name
 * (audited, never a secret).
 */
final readonly class CallOrigin
{
    /**
     * Wires the origin.
     */
    public function __construct(public string $channel = 'web', public ?string $tokenId = null, public ?string $tokenName = null)
    {
    }
}
