<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;
use function strlen;

/**
 * What a sealed secret is bound to: the tenant and a purpose (`issuer.iban`), so a sealed value moved to another
 * tenant's row or column cannot be opened.
 */
final readonly class SecretContext
{
    /**
     * @throws InvalidArgumentException a malformed purpose
     */
    public function __construct(public TenantRef $tenant, public string $purpose)
    {
        if (preg_match('/\A[a-z][a-z0-9_.]{0,63}\z/D', $purpose) !== 1) {
            throw new InvalidArgumentException('A secret purpose is a-z, 0-9, "_" or ".", letter first.');
        }
    }

    /**
     * The associated data of the seal (tenant and purpose, length-prefixed).
     */
    public function associatedData(): string
    {
        return strlen($this->tenant->value) . ':' . $this->tenant->value . '|' . $this->purpose;
    }
}
