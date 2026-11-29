<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\CustomerOption;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\RecipientOption;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * The host's customer records (optional, Q-IK-5): none by default (the customer is typed on the draft). The host checks
 * its own permissions for the current actor and answers nothing it would not show.
 */
interface InvoiceCustomerProviderInterface
{
    /**
     * Customers matching a text, at most `$limit`.
     *
     * @return list<CustomerOption>
     */
    public function search(TenantRef $tenant, string $text, int $limit): array;

    /**
     * The snapshot of a customer, or null when missing or hidden.
     */
    public function snapshot(TenantRef $tenant, CustomerRef $customer): ?CustomerSnapshot;

    /**
     * The suggested recipients of the customer's invoices (billing contacts).
     *
     * @return list<RecipientOption>
     */
    public function contacts(TenantRef $tenant, CustomerRef $customer): array;
}
