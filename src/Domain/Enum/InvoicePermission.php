<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Permissions the host maps to its own keys (for example crm.invoices.view / .issue / .manage and crm.amounts.view). Every read needs view and amounts_view; writes need issue; settings need manage.
 */
enum InvoicePermission: string
{
    case View        = 'view';
    case Issue       = 'issue';
    case Manage      = 'manage';
    case AmountsView = 'amounts_view';
}
