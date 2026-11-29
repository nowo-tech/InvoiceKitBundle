<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxIdKind;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;

use function is_numeric;

/**
 * The issuer profile as plain fields (the snapshot frozen on an issued invoice, and the kit's issuer storage) and back.
 * The IBAN is never a plain field: only its masked form (`iban_masked`) is, the value itself is sealed apart. Stateless.
 *
 * @internal
 */
final class IssuerSnapshot
{
    /**
     * The plain fields of a profile.
     *
     * @return array<string, string|null>
     */
    public static function fields(IssuerProfile $issuer): array
    {
        $address = $issuer->address;

        return [
            'legal_name'     => $issuer->legalName,
            'trade_name'     => $issuer->tradeName,
            'tax_id'         => $issuer->taxId?->value,
            'tax_id_key'     => $issuer->taxId?->key,
            'tax_id_kind'    => $issuer->taxId?->kind->value,
            'country'        => $address?->country,
            'address_line1'  => $address?->line1,
            'address_line2'  => $address?->line2,
            'postal_code'    => $address?->postalCode,
            'city'           => $address?->city,
            'region'         => $address?->region,
            'email'          => $issuer->email,
            'phone'          => $issuer->phone,
            'bic'            => $issuer->bic,
            'account_holder' => $issuer->accountHolder,
            'default_notes'  => $issuer->defaultNotes,
            'legal_footer'   => $issuer->legalFooter,
            'logo_data_uri'  => $issuer->logoDataUri,
            'payment_terms'  => (string) $issuer->paymentTermsDays,
            'withholding_e4' => $issuer->defaultWithholding instanceof Percent ? (string) $issuer->defaultWithholding->e4 : null,
            'iban_masked'    => $issuer->iban?->masked(),
        ];
    }

    /**
     * The profile of plain fields (fields that no longer pass their rule are left out) with the opened IBAN.
     *
     * @param array<string, string|null> $f
     */
    public static function profile(array $f, ?Iban $iban): IssuerProfile
    {
        $country = $f['country'] ?? null;
        try {
            $address = $country === null ? null : new PostalAddress($country, $f['address_line1'] ?? null, $f['address_line2'] ?? null, $f['postal_code'] ?? null, $f['city'] ?? null, $f['region'] ?? null);
        } catch (InvalidArgumentException) {
            $address = null;
        }
        try {
            $taxId = ($f['tax_id'] ?? null) === null ? null : new TaxId((string) $f['tax_id'], $address?->country, TaxIdKind::tryFrom((string) ($f['tax_id_kind'] ?? '')) ?? TaxIdKind::Other);
        } catch (InvalidArgumentException) {
            $taxId = null;
        }
        $terms       = $f['payment_terms'] ?? null;
        $withholding = $f['withholding_e4'] ?? null;

        return new IssuerProfile(
            $f['legal_name'] ?? null,
            $taxId,
            $address,
            $f['trade_name'] ?? null,
            $f['email'] ?? null,
            $f['phone'] ?? null,
            $iban,
            $f['bic'] ?? null,
            $f['account_holder'] ?? null,
            is_numeric($terms) ? (int) $terms : 30,
            $f['default_notes'] ?? null,
            $f['legal_footer'] ?? null,
            is_numeric($withholding) ? new Percent((int) $withholding) : null,
            $f['logo_data_uri'] ?? null,
        );
    }
}
