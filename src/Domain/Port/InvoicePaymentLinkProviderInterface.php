<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * Host port (block D3, FR-042): the host's online *Pay* link of an invoice with something outstanding (the host's
 * public pay page, its gateway and its keys: the kit stores no gateway secret and moves no money). Asked outside every
 * write unit, only for an invoice that can still be paid; null: no link. Only an absolute `https://` URL of at most
 * 2048 characters without spaces or control characters is shown (anything else is ignored); a throw counts as none.
 * The payment itself comes back through the host's webhook and `InvoicePaymentServiceInterface::recordFromGateway()`.
 * Default: none.
 */
interface InvoicePaymentLinkProviderInterface
{
    /**
     * The pay link of the invoice for `$outstanding`, or null.
     */
    public function linkFor(TenantRef $tenant, InvoiceId $invoice, Money $outstanding): ?string;
}
