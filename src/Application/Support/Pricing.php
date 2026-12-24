<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Exception\AmountOverflowException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Tax\InvoiceTotals;
use Nowo\InvoiceKitBundle\Domain\Tax\InvoiceTotalsCalculator;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxRuleResolver;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;

/**
 * The totals of a set of lines for an issuer country, a customer address, a currency and an optional exchange rate:
 * the scenario's rules applied to each line, the pure calculator, and EUR counter-values for a non-euro invoice of a
 * Spanish issuer (Q-IK-11). An overflow is the invalid input `error.total_too_large`. Block B ({@see TaxOptions}): a
 * forced scenario, the intra-EU reverse charge, the withholding rate and the recargo de equivalencia, which applies to
 * the standard lines of a domestic invoice at the catalogue's recargo rate of their VAT rate. Stateless.
 *
 * @internal
 */
final class Pricing
{
    /**
     * The scenario, the lines under its rules and the totals.
     *
     * @param list<LineInput> $lines
     *
     * @throws InvalidInputException
     *
     * @return array{0: TaxScenario, 1: list<LineInput>, 2: InvoiceTotals}
     */
    public static function price(?string $issuerCountry, ?PostalAddress $customer, array $lines, string $currency, int $exponent, ?ExchangeRate $rate, TaxOptions $tax = new TaxOptions()): array
    {
        $scenario = $tax->scenario ?? ($customer instanceof PostalAddress ? TaxRuleResolver::scenario($issuerCountry, $customer, $tax->reverseCharge) : TaxScenario::Domestic);
        $applied  = [];
        foreach ($lines as $line) {
            $line      = TaxRuleResolver::apply($scenario, $line);
            $surcharge = match (true) {
                $tax->keepSurcharges                                                             => $line->surchargeRateE4,
                $scenario === TaxScenario::Domestic && $line->category === TaxCategory::Standard => $tax->surcharges[$line->taxRateE4] ?? 0,
                default                                                                          => 0,
            };
            $applied[] = $line->surchargeRateE4 === $surcharge ? $line : $line->withTax($line->category, $line->taxRateE4, $surcharge, $line->exemptionCode);
        }
        try {
            $totals = InvoiceTotalsCalculator::compute($applied, $tax->withholding);
            if ($issuerCountry === 'ES' && $currency !== 'EUR' && $rate instanceof ExchangeRate) {
                $totals = InvoiceTotalsCalculator::withEur($totals, $exponent, $rate->perEurE6);
            }
        } catch (AmountOverflowException) {
            throw InvalidInputException::field('lines', 'error.total_too_large');
        }

        return [$scenario, $applied, $totals];
    }
}
