<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDetail;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\Decimal;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;

use function array_key_exists;
use function is_array;
use function is_scalar;
use function strtoupper;
use function trim;

/**
 * The draft form's data and its conversion into a {@see DraftInput}: decimals typed in the currency's exponent, quantities
 * with up to 3 decimals, rates in percent; the blank rows of the editor are ignored. Every parse problem is an invalid
 * input keyed by its form field. Stateless.
 */
final class DraftForms
{
    /** Blank line rows added to the editor. */
    public const BLANK_ROWS = 3;

    /**
     * The form data of a new draft.
     *
     * @return array<string, mixed>
     */
    public static function blank(string $series, string $currency, string $locale): array
    {
        return ['series' => $series, 'customer_kind' => CustomerKind::Business->value, 'currency' => $currency, 'locale' => $locale, 'lines' => self::rows([])];
    }

    /**
     * The form data of a draft.
     *
     * @return array<string, mixed>
     */
    public static function data(InvoiceDetail $detail): array
    {
        $view     = $detail->invoice;
        $customer = $detail->customer;
        $lines    = [];
        foreach ($detail->lines as $line) {
            $lines[] = [
                'description'      => $line->description,
                'quantity'         => Decimal::format($line->quantityE4, 4),
                'unit_price'       => Decimal::format($line->unitPriceMinor, $view->exponent),
                'discount_percent' => $line->discountPercentE4 === null ? null : Decimal::format($line->discountPercentE4, 4),
                'discount_amount'  => $line->discountMinor === null ? null : Decimal::format($line->discountMinor, $view->exponent),
                'tax_category'     => $line->taxCategory->value,
                'tax_rate'         => Decimal::format($line->taxRateE4, 4),
                'exemption_code'   => $line->exemptionCode?->value,
                'exemption_reason' => $line->exemptionReason,
                'supply_kind'      => $line->supplyKind->value,
                'withholding'      => $line->subjectToWithholding,
            ];
        }

        return [
            'series'                 => $view->seriesKey,
            'customer_name'          => $customer?->legalName,
            'customer_kind'          => ($customer->kind ?? CustomerKind::Business)->value,
            'customer_tax_id'        => $customer?->taxId?->value,
            'customer_country'       => $customer?->address->country,
            'customer_address_line1' => $customer?->address->line1,
            'customer_postal_code'   => $customer?->address->postalCode,
            'customer_city'          => $customer?->address->city,
            'customer_email'         => $customer?->email,
            'currency'               => $view->currency,
            'rate'                   => $detail->rate?->decimal(),
            'withholding_rate'       => $detail->withholdingChoiceE4 === null ? null : Decimal::format($detail->withholdingChoiceE4, 4),
            'recargo'                => $detail->recargoChoice === null ? null : ($detail->recargoChoice ? '1' : '0'),
            'locale'                 => $detail->locale,
            'operation_date'         => $detail->operationDate?->value,
            'due_date'               => $view->dueDate?->value,
            'payment_terms'          => $detail->paymentTerms,
            'customer_notes'         => $detail->customerNotes,
            'lines'                  => self::rows($lines),
            'version'                => (string) $view->version,
        ];
    }

    /**
     * The input of submitted form data: a draft of `$type`; with `$fixedCurrency`, a rectifying draft (no customer,
     * currency, rate nor tax choices; no `lines` key: a full one, its lines kept).
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidInputException
     */
    public static function input(array $data, DateImmutable $today, DocumentType $type = DocumentType::Invoice, ?string $fixedCurrency = null): DraftInput
    {
        $errors   = [];
        $currency = strtoupper($fixedCurrency ?? self::text($data, 'currency') ?? '');
        try {
            $exponent = Currency::of($currency)->exponent;
        } catch (InvalidArgumentException) {
            throw InvalidInputException::field('currency', 'error.currency');
        }
        $customer = null;
        $name     = self::text($data, 'customer_name');
        if ($name !== null) {
            try {
                $country  = strtoupper(self::text($data, 'customer_country') ?? '');
                $taxId    = self::text($data, 'customer_tax_id');
                $customer = new CustomerSnapshot($name, new PostalAddress($country, self::text($data, 'customer_address_line1'), null, self::text($data, 'customer_postal_code'), self::text($data, 'customer_city')), $taxId === null ? null : new TaxId($taxId, $country), self::text($data, 'customer_email'), CustomerKind::tryFrom(self::text($data, 'customer_kind') ?? '') ?? CustomerKind::Business);
            } catch (InvalidArgumentException) {
                $errors['customer_name'] = 'error.customer';
            }
        }
        $rate  = null;
        $typed = self::text($data, 'rate');
        if ($typed !== null && $currency !== 'EUR') {
            try {
                $rate = ExchangeRate::fromDecimal(Currency::of($currency), $typed, $today);
            } catch (InvalidArgumentException) {
                $errors['rate'] = 'error.rate';
            }
        }
        $dates = [];
        foreach (['operation_date', 'due_date'] as $field) {
            $value = self::text($data, $field);
            try {
                $dates[$field] = $value === null ? null : new DateImmutable($value);
            } catch (InvalidArgumentException) {
                $errors[$field] = 'error.date';
                $dates[$field]  = null;
            }
        }
        $withholding = null;
        $typedRate   = self::text($data, 'withholding_rate');
        if ($typedRate !== null) {
            try {
                $withholding = new Percent(Decimal::parse($typedRate, 4));
            } catch (InvalidArgumentException) {
                $errors['withholding_rate'] = 'error.withholding_rate';
            }
        }
        $recargo = match (self::text($data, 'recargo')) {
            '1'     => true,
            '0'     => false,
            default => null,
        };
        $lines = array_key_exists('lines', $data) ? [] : null;
        foreach (is_array($data['lines'] ?? null) ? $data['lines'] : [] as $n => $row) {
            if (!is_array($row) || self::text($row, 'description') === null) {
                continue;
            }
            try {
                $lines[] = self::line($row, $exponent);
            } catch (InvalidArgumentException) {
                $errors['lines_' . $n] = 'error.line';
            }
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
        if ($fixedCurrency !== null) {
            return new DraftInput(null, null, self::text($data, 'series'), null, self::text($data, 'locale'), $dates['operation_date'], $dates['due_date'], self::text($data, 'payment_terms') ?? '', self::text($data, 'customer_notes') ?? '', null, null, $lines, DocumentType::Rectifying, clearOperationDate: !$dates['operation_date'] instanceof DateImmutable);
        }

        return new DraftInput(
            $customer,
            null,
            self::text($data, 'series'),
            $currency,
            self::text($data, 'locale'),
            $dates['operation_date'],
            $dates['due_date'],
            self::text($data, 'payment_terms') ?? '',
            self::text($data, 'customer_notes') ?? '',
            null,
            $rate,
            $lines,
            $type,
            clearOperationDate: !$dates['operation_date'] instanceof DateImmutable,
            clearRate: !$rate instanceof ExchangeRate,
            withholdingRate: $withholding,
            recargo: $recargo,
        );
    }

    /**
     * One line of a submitted row.
     *
     * @param array<mixed> $row
     *
     * @throws InvalidArgumentException
     */
    private static function line(array $row, int $exponent): DraftLineInput
    {
        $percent  = self::text($row, 'discount_percent');
        $amount   = self::text($row, 'discount_amount');
        $category = TaxCategory::tryFrom(self::text($row, 'tax_category') ?? '') ?? TaxCategory::Standard;
        $code     = self::text($row, 'exemption_code');

        return new DraftLineInput(
            (string) self::text($row, 'description'),
            Decimal::parse(self::text($row, 'quantity') ?? '1', 4, 3),
            Decimal::parse(self::text($row, 'unit_price') ?? '0', $exponent),
            Decimal::parse(self::text($row, 'tax_rate') ?? '0', 4),
            $category,
            SupplyKind::tryFrom(self::text($row, 'supply_kind') ?? '') ?? SupplyKind::Services,
            $percent === null ? null : Decimal::parse($percent, 4),
            $amount === null ? null : Decimal::parse($amount, $exponent),
            $code === null ? null : ExemptionCode::tryFrom($code),
            self::text($row, 'exemption_reason'),
            subjectToWithholding: ($row['withholding'] ?? false) === true,
        );
    }

    /**
     * The trimmed text of a field, null when empty.
     *
     * @param array<mixed> $data
     */
    private static function text(array $data, string $field): ?string
    {
        $value = $data[$field] ?? null;
        $text  = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    /**
     * The line rows plus the blank rows of the editor.
     *
     * @param list<array<string, mixed>> $lines
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(array $lines): array
    {
        for ($i = 0; $i < self::BLANK_ROWS; ++$i) {
            $lines[] = ['tax_category' => TaxCategory::Standard->value, 'supply_kind' => SupplyKind::Services->value, 'quantity' => '1'];
        }

        return $lines;
    }
}
