<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Fixtures;

use Nowo\InvoiceKitBundle\Domain\Port\InvoicePaymentLinkProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The test host's Pay link provider (block D3): a fixed https URL with the invoice id and the outstanding amount.
 */
final class TestPayLinks implements InvoicePaymentLinkProviderInterface
{
    public function linkFor(TenantRef $tenant, InvoiceId $invoice, Money $outstanding): string
    {
        return 'https://pay.example.com/' . $invoice->value . '/' . $outstanding->minor;
    }
}
