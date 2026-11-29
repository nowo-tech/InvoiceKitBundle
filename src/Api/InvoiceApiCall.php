<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * One call of the operations layer: the operation, the principal, the tenant (the host's tenant of the request or of
 * the agent session), the path / query parameters (`id`, `type`, filters) and the JSON body, the `Idempotency-Key`
 * (writes) and the `If-Match` version (versioned writes).
 */
final readonly class InvoiceApiCall
{
    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $body
     */
    public function __construct(
        public InvoiceApiOperation $operation,
        public InvoiceApiPrincipal $principal,
        public TenantRef $tenant,
        public array $params = [],
        public array $body = [],
        public ?string $idempotencyKey = null,
        public ?int $ifMatch = null,
    ) {
    }
}
