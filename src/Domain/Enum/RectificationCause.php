<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * The cause of a rectifying invoice (RD 1619/2012 art. 15, the VeriFactu `TipoFactura` R1 – R4): R1 legal error or
 * art. 80.1, 80.2 and 80.6 LIVA (a price or quantity mistake, a return, a discount after the issue); R2 art. 80.3
 * (insolvency proceedings); R3 art. 80.4 (bad debt); R4 any other cause. R5 (simplified invoices) is out of scope.
 */
enum RectificationCause: string
{
    case R1 = 'R1';
    case R2 = 'R2';
    case R3 = 'R3';
    case R4 = 'R4';
}
