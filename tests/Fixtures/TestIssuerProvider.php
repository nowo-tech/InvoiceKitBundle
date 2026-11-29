<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Fixtures;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * A host issuer provider (`issuer.storage: provider`).
 */
final readonly class TestIssuerProvider implements InvoiceIssuerProviderInterface
{
    public function issuerOf(TenantRef $tenant): IssuerProfile
    {
        return new IssuerProfile('Host Issuer SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 1', null, '28013', 'Madrid'));
    }
}
