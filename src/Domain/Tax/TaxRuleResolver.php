<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Tax;

use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;

use function in_array;
use function str_starts_with;

/**
 * The tax scenario of an invoice and its effect on the lines (contract §12):
 *
 * - **Domestic**: the issuer and the customer in the same country, or a customer in another EU state without the
 *   reverse charge (no valid VIES answer, or a consumer; B2C distance sales are domestic, OSS is out of scope): the
 *   lines keep their category and catalogue rate; an exempt line carries its exemption code and reason.
 * - **Intra-EU B2B** (block B): an issuer and a customer inside the EU VAT area in different member states, with the
 *   reverse charge (a valid VIES answer, or a failed one confirmed at the issue): every line at reverse charge, 0 %;
 *   goods are the exempt intra-Community supply (`E5`, art. 25 LIVA), services are located at the customer (art. 196
 *   Directive 2006/112/EC, VeriFactu `N2`), each with its legal mention.
 * - **Export**: an issuer inside the EU VAT area and a customer outside it (the Canary Islands, Ceuta and Melilla are
 *   outside, Q-IK-15), or an issuer outside the area and a customer in another country: every line at 0 %, goods
 *   exempt `E2` (art. 21 LIVA), services not subject `N2` (art. 69 LIVA), with the legal mention.
 *
 * Pure and stateless.
 */
final class TaxRuleResolver
{
    /** EU member states (ISO 3166-1 alpha-2). */
    public const EU = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    /**
     * The scenario for an issuer country (null: not configured yet, domestic) and the customer's address; with
     * `$reverseCharge` (block B: the customer is a business of another member state with a valid VIES answer, or a
     * failed one confirmed) an intra-EU customer of another member state is intra-EU B2B.
     */
    public static function scenario(?string $issuerCountry, PostalAddress $customer, bool $reverseCharge = false): TaxScenario
    {
        if ($issuerCountry === null) {
            return TaxScenario::Domestic;
        }
        $issuerInside   = self::insideEuVatArea($issuerCountry, null);
        $customerInside = self::insideEuVatArea($customer->country, $customer->postalCode);
        if ($issuerInside) {
            if (!$customerInside) {
                return TaxScenario::Export;
            }

            return $reverseCharge && $customer->country !== $issuerCountry ? TaxScenario::IntraEuB2b : TaxScenario::Domestic;
        }

        return $customer->country === $issuerCountry ? TaxScenario::Domestic : TaxScenario::Export;
    }

    /**
     * Whether an address is inside the EU VAT area: an EU member state, except the Spanish territories outside it
     * (Canary Islands 35 / 38, Ceuta 51, Melilla 52 by postal code).
     */
    public static function insideEuVatArea(string $country, ?string $postalCode): bool
    {
        if (!in_array($country, self::EU, true)) {
            return false;
        }
        if ($country === 'ES' && $postalCode !== null) {
            foreach (['35', '38', '51', '52'] as $prefix) {
                if (str_starts_with($postalCode, $prefix)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether a customer needs a VIES check (block B, FR-023): an issuer inside the EU VAT area and a business customer
     * with a tax id in another member state inside it.
     */
    public static function needsVies(?string $issuerCountry, PostalAddress $customer, bool $business, bool $hasTaxId): bool
    {
        return $issuerCountry !== null && $business && $hasTaxId && $customer->country !== $issuerCountry
            && self::insideEuVatArea($issuerCountry, null) && self::insideEuVatArea($customer->country, $customer->postalCode);
    }

    /**
     * Whether the IRPF withholding is offered (block B, FR-024): a Spanish issuer and a Spanish business customer.
     */
    public static function offersWithholding(?string $issuerCountry, ?PostalAddress $customer, bool $business): bool
    {
        return $issuerCountry === 'ES' && $business && $customer?->country === 'ES';
    }

    /**
     * The line under the scenario's rules (export: 0 %, goods `E2`, services not subject; intra-EU B2B: reverse charge
     * 0 %, goods `E5`).
     */
    public static function apply(TaxScenario $scenario, LineInput $line): LineInput
    {
        $goods = $line->supplyKind === SupplyKind::Goods;

        return match ($scenario) {
            TaxScenario::Export     => $goods ? $line->withTax(TaxCategory::Exempt, 0, 0, ExemptionCode::E2) : $line->withTax(TaxCategory::NotSubject, 0, 0, null),
            TaxScenario::IntraEuB2b => $line->withTax(TaxCategory::ReverseCharge, 0, 0, $goods ? ExemptionCode::E5 : null),
            default                 => $line,
        };
    }

    /**
     * The translation keys of the legal mentions of an invoice (frozen at issue in the customer's locale): the export or
     * intra-EU B2B mention per supply kind present, and one per exemption code of the domestic exempt lines. A Spanish
     * issuer (the default; also an unknown one) cites Law 37/1992 and the Directive; any other issuer the Directive
     * 2006/112/EC only (`mention.eu.*`; its exempt lines get the generic exemption mention, the E1 – E6 codes being
     * Spanish).
     *
     * @param list<LineInput> $lines the lines after {@see self::apply()}
     *
     * @return list<string>
     */
    public static function mentions(TaxScenario $scenario, array $lines, ?string $issuerCountry = 'ES'): array
    {
        $other = $issuerCountry !== null && $issuerCountry !== 'ES';
        $eu    = $other ? 'mention.eu.' : 'mention.';
        $keys  = [];
        foreach ($lines as $line) {
            $key = match (true) {
                $scenario === TaxScenario::Export && $line->supplyKind === SupplyKind::Goods     => $eu . 'export_goods',
                $scenario === TaxScenario::Export                                                => $eu . 'export_services',
                $scenario === TaxScenario::IntraEuB2b && $line->supplyKind === SupplyKind::Goods => $eu . 'intra_eu_goods',
                $scenario === TaxScenario::IntraEuB2b                                            => 'mention.reverse_charge',
                $line->category === TaxCategory::Exempt && $line->exemptionCode !== null         => $other ? 'mention.eu.exempt' : 'mention.exempt.' . $line->exemptionCode->value,
                default                                                                          => null,
            };
            if ($key !== null && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
