<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;

/**
 * Who calls the API or an agent tool (contract §15): the acting person, the grant, the reach, the token id and name
 * (audited), the channel (`api` or `mcp`) and an opaque host context. Built by the host's authenticator per call.
 */
final readonly class InvoiceApiPrincipal
{
    /** The JSON API channel. */
    public const API = 'api';

    /** The agent tools channel. */
    public const MCP = 'mcp';

    /**
     * Wires the principal.
     */
    public function __construct(
        public ActorRef $actor,
        public InvoiceApiGrant $grant,
        public InvoiceApiReach $reach,
        public ?string $tokenId = null,
        public ?string $tokenName = null,
        public string $channel = self::API,
        public ?object $hostContext = null,
    ) {
    }
}
