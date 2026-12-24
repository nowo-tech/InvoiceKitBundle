<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Who recorded a payment (block D): a person on the page or the API (`manual`), or the host's payment webhook through
 * the payment service's `recordFromGateway()` (`gateway`, block D3).
 */
enum PaymentOrigin: string
{
    case Manual  = 'manual';
    case Gateway = 'gateway';
}
