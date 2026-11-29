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
 * The tax scenario of an invoice and its effect on the lines (contract §12; block A):
 *
 * - **Domestic**: the issuer and the customer in the same country, or a customer in another EU state (intra-EU reverse
 *   charge needs the VIES check of block B; B2C distance sales are domestic, OSS is out of scope): the lines keep their
 *   category and catalogue rate; an exempt line carries its exemption code and reason.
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
     * The scenario for an issuer country (null: not configured yet, domestic) and the customer's address.
     */
    public static function scenario(?string $issuerCountry, PostalAddress $customer): TaxScenario
    {
        if ($issuerCountry === null) {
            return TaxScenario::Domestic;
        }
        $issuerInside   = self::insideEuVatArea($issuerCountry, null);
        $customerInside = self::insideEuVatArea($customer->country, $customer->postalCode);
        if ($issuerInside) {
            return $customerInside ? TaxScenario::Domestic : TaxScenario::Export;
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
     * The line under the scenario's rules (export: 0 %, goods `E2`, services not subject).
     */
    public static function apply(TaxScenario $scenario, LineInput $line): LineInput
    {
        if ($scenario !== TaxScenario::Export) {
            return $line;
        }

        return $line->supplyKind === SupplyKind::Goods
            ? $line->withTax(TaxCategory::Exempt, 0, 0, ExemptionCode::E2)
            : $line->withTax(TaxCategory::NotSubject, 0, 0, null);
    }

    /**
     * The translation keys of the legal mentions of an invoice (frozen at issue in the customer's locale): the export
     * mention per supply kind present, and one per exemption code of the domestic exempt lines.
     *
     * @param list<LineInput> $lines the lines after {@see self::apply()}
     *
     * @return list<string>
     */
    public static function mentions(TaxScenario $scenario, array $lines): array
    {
        $keys = [];
        foreach ($lines as $line) {
            $key = match (true) {
                $scenario === TaxScenario::Export && $line->supplyKind === SupplyKind::Goods => 'mention.export_goods',
                $scenario === TaxScenario::Export                                            => 'mention.export_services',
                $line->category === TaxCategory::Exempt && $line->exemptionCode !== null     => 'mention.exempt.' . $line->exemptionCode->value,
                default                                                                      => null,
            };
            if ($key !== null && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
