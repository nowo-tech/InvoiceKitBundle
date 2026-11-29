<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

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
 * Spanish issuer (Q-IK-11). An overflow is the invalid input `error.total_too_large`. Stateless.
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
     * @return array{0: TaxScenario, 1: list<LineInput>, 2: InvoiceTotals}
     *
     * @throws InvalidInputException
     */
    public static function price(?string $issuerCountry, ?PostalAddress $customer, array $lines, string $currency, int $exponent, ?ExchangeRate $rate): array
    {
        $scenario = $customer instanceof PostalAddress ? TaxRuleResolver::scenario($issuerCountry, $customer) : TaxScenario::Domestic;
        $applied  = [];
        foreach ($lines as $line) {
            $applied[] = TaxRuleResolver::apply($scenario, $line);
        }
        try {
            $totals = InvoiceTotalsCalculator::compute($applied);
            if ($issuerCountry === 'ES' && $currency !== 'EUR' && $rate instanceof ExchangeRate) {
                $totals = InvoiceTotalsCalculator::withEur($totals, $exponent, $rate->perEurE6);
            }
        } catch (AmountOverflowException) {
            throw InvalidInputException::field('lines', 'error.total_too_large');
        }

        return [$scenario, $applied, $totals];
    }
}
