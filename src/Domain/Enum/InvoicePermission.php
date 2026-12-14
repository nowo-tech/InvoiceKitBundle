<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Permissions the host maps to its own keys (for example crm.invoices.view / .issue / .manage and crm.amounts.view). Every read needs view and amounts_view; writes need issue + amounts_view; settings need manage alone (0.3.0+, they carry no amount).
 */
enum InvoicePermission: string
{
    case View        = 'view';
    case Issue       = 'issue';
    case Manage      = 'manage';
    case AmountsView = 'amounts_view';
}
