<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Exception\AmountOverflowException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Tax\InvoiceTotalsCalculator;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use Nowo\InvoiceKitBundle\Domain\Value\Quantity;
use Nowo\InvoiceKitBundle\Domain\Value\TaxRateOption;
use Nowo\InvoiceKitBundle\Domain\Value\Text;

use function abs;
use function count;

/**
 * The rules of draft lines (FR-006, FR-010): every problem keyed `lines.<n>.<field>` (n from 0): a one-line description,
 * a positive quantity, a unit price within ±10^13 minor units, a discount that is a percentage or an amount (≥ 0, not
 * above the line), a rate between 0 and 100 % (one of the issuer country's catalogue rates when it has one), an exempt
 * line with its exemption code and reason; standard and exempt categories only in block A. Stateless.
 *
 * @internal
 */
final class LineRules
{
    /** Largest unit price magnitude (minor units). */
    public const MAX_PRICE = 10_000_000_000_000;

    /**
     * Checks the lines.
     *
     * @param list<DraftLineInput> $lines
     * @param list<TaxRateOption> $catalogue the issuer country's rates (empty: any rate)
     *
     * @throws InvalidInputException
     */
    public static function check(array $lines, int $max, array $catalogue): void
    {
        $errors = [];
        if (count($lines) > $max) {
            $errors['lines'] = 'error.too_many_lines';
        }
        foreach ($lines as $n => $line) {
            $p = 'lines.' . $n . '.';
            if (!Text::isLine($line->description, 2000)) {
                $errors[$p . 'description'] = 'error.line_description';
            }
            try {
                new Quantity($line->quantityE4);
            } catch (InvalidArgumentException) {
                $errors[$p . 'quantity'] = 'error.quantity';
            }
            if (abs($line->unitPriceMinor) > self::MAX_PRICE) {
                $errors[$p . 'unit_price'] = 'error.unit_price';
            }
            if ($line->discountPercentE4 !== null && $line->discountMinor !== null) {
                $errors[$p . 'discount'] = 'error.discount_both';
            } elseif ($line->discountPercentE4 !== null && ($line->discountPercentE4 < 0 || $line->discountPercentE4 > Percent::HUNDRED)) {
                $errors[$p . 'discount'] = 'error.discount';
            } elseif ($line->discountMinor !== null && ($line->discountMinor < 0 || $line->discountMinor > self::gross($line))) {
                $errors[$p . 'discount'] = 'error.discount';
            }
            $errors += self::tax($line, $p, $catalogue);
            foreach (['productRef' => 128, 'sku' => 64, 'sourceLineRef' => 128] as $field => $length) {
                $value = $line->{$field};
                if ($value !== null && !Text::isLine($value, $length)) {
                    $errors[$p . $field] = 'error.reference';
                }
            }
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
    }

    /**
     * The rounded gross of a line (quantity × price), 0 when it cannot be computed.
     */
    private static function gross(DraftLineInput $line): int
    {
        try {
            return InvoiceTotalsCalculator::lineBase(new LineInput($line->quantityE4, $line->unitPriceMinor, 0));
        } catch (AmountOverflowException|InvalidArgumentException) {
            return 0;
        }
    }

    /**
     * The calculator's view of a checked line.
     */
    public static function input(DraftLineInput $line): LineInput
    {
        return new LineInput($line->quantityE4, $line->unitPriceMinor, $line->taxCategory === TaxCategory::Exempt ? 0 : $line->taxRateE4, $line->taxCategory, $line->discountPercentE4, $line->discountMinor, 0, $line->taxCategory === TaxCategory::Exempt ? $line->exemptionCode : null, $line->subjectToWithholding, $line->supplyKind);
    }

    /**
     * The tax problems of one line.
     *
     * @param list<TaxRateOption> $catalogue
     *
     * @return array<string, string>
     */
    private static function tax(DraftLineInput $line, string $p, array $catalogue): array
    {
        if ($line->taxCategory === TaxCategory::Exempt) {
            $errors = [];
            if (!$line->exemptionCode instanceof ExemptionCode) {
                $errors[$p . 'exemption_code'] = 'error.exemption_code';
            }
            if ($line->exemptionReason === null || !Text::isLine($line->exemptionReason, 200)) {
                $errors[$p . 'exemption_reason'] = 'error.exemption_reason';
            }

            return $errors;
        }
        if ($line->taxCategory !== TaxCategory::Standard) {
            return [$p . 'tax_category' => 'error.tax_category'];
        }
        if ($line->taxRateE4 < 0 || $line->taxRateE4 > Percent::HUNDRED) {
            return [$p . 'tax_rate' => 'error.tax_rate'];
        }
        if ($catalogue === []) {
            return [];
        }
        foreach ($catalogue as $option) {
            if ($option->rateE4 === $line->taxRateE4) {
                return [];
            }
        }

        return [$p . 'tax_rate' => 'error.tax_rate_unknown'];
    }
}
