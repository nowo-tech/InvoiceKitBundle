<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use RuntimeException;

/**
 * Seals secrets at rest (the issuer IBAN in the kit's storage; block C certificates), bound to their context (tenant +
 * purpose). Default: libsodium with the keys of `secrets.keys` (the first one seals, all open).
 */
interface InvoiceSecretBoxInterface
{
    /**
     * The sealed form of `$plaintext`: printable ASCII (base64), at most 1024 characters for short secrets.
     *
     * @throws RuntimeException no key configured
     */
    public function seal(string $plaintext, SecretContext $context): string;

    /**
     * The plaintext of a sealed value.
     *
     * @throws RuntimeException unknown key, wrong context or tampered value
     */
    public function unseal(string $sealed, SecretContext $context): string;
}
