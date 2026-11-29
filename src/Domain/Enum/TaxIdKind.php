<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Enum;

/**
 * Kinds of tax ids the validator recognises.
 */
enum TaxIdKind: string
{
    case EsNif = 'es_nif';
    case EsNie = 'es_nie';
    case EsCif = 'es_cif';
    case EuVat = 'eu_vat';
    case Other = 'other';
}
