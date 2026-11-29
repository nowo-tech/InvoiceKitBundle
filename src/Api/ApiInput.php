<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

use BackedEnum;
use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceFilter;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;

use function array_diff;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function preg_match;

/**
 * Strict parsing of the API's parameters and bodies (contract §15): unknown keys, wrong types and values out of their
 * rule are refused as `INPUT_001` with field keys (`lines.2.quantity_e4` => `error.integer`); amounts and e4 values are
 * JSON integers; repeatable parameters accept one string or a list; a typed rate is always stored as `manual`.
 * Stateless.
 *
 * @internal
 */
final class ApiInput
{
    /** The filter parameters (list and totals). */
    public const FILTER = ['type', 'lifecycle', 'delivery', 'payment', 'overdue', 'customer', 'series_key', 'from', 'to', 'currency', 'source', 'q'];

    /** The list parameters besides the filter. */
    public const PAGE = ['sort', 'direction', 'page', 'per_page'];

    /** The draft body keys. */
    public const DRAFT = ['source', 'customer', 'customer_ref', 'series_key', 'currency', 'locale', 'due_date', 'operation_date', 'payment_terms', 'customer_notes', 'internal_notes', 'rate', 'lines'];

    /** The typed customer keys. */
    public const CUSTOMER = ['name', 'tax_id', 'country', 'address_line1', 'address_line2', 'postal_code', 'city', 'region', 'email', 'kind', 'natural_person', 'locale'];

    /** The line keys. */
    public const LINE = ['description', 'quantity_e4', 'unit_price', 'tax_rate_e4', 'tax_category', 'supply_kind', 'discount_percent_e4', 'discount', 'exemption_code', 'exemption_reason', 'product_ref', 'sku', 'source_line_ref'];

    /**
     * The list query of the parameters.
     *
     * @param array<string, mixed> $params
     *
     * @throws InvalidInputException
     */
    public static function listQuery(array $params): InvoiceListQuery
    {
        $errors = self::unknown($params, [...self::FILTER, ...self::PAGE]);
        $filter = self::filterOf($params, $errors);
        $sort   = self::optString($params, 'sort', $errors) ?? 'created_at';
        $dir    = self::optString($params, 'direction', $errors) ?? 'desc';
        $page   = self::optInt($params, 'page', $errors) ?? 1;
        $per    = self::optInt($params, 'per_page', $errors) ?? 25;
        if (!in_array($sort, InvoiceListQuery::SORTS, true)) {
            $errors['sort'] = 'error.sort';
        }
        if ($dir !== 'asc' && $dir !== 'desc') {
            $errors['direction'] = 'error.direction';
        }
        if ($page < 1 || $page > 10_000) {
            $errors['page'] = 'error.page';
        }
        if (!in_array($per, InvoiceListQuery::PER_PAGE, true)) {
            $errors['per_page'] = 'error.per_page';
        }
        self::fail($errors);

        return new InvoiceListQuery($filter ?? new InvoiceFilter(), $sort, $dir, $page, $per);
    }

    /**
     * The filter of the parameters (the totals by series).
     *
     * @param array<string, mixed> $params
     *
     * @throws InvalidInputException
     */
    public static function filter(array $params): InvoiceFilter
    {
        $errors = self::unknown($params, self::FILTER);
        $filter = self::filterOf($params, $errors);
        self::fail($errors);

        return $filter ?? new InvoiceFilter();
    }

    /**
     * The document type parameter (default invoice).
     *
     * @param array<string, mixed> $params
     *
     * @throws InvalidInputException
     */
    public static function type(array $params): DocumentType
    {
        $errors = self::unknown($params, ['type']);
        $type   = self::optString($params, 'type', $errors);
        $value  = $type === null ? DocumentType::Invoice : DocumentType::tryFrom($type);
        if ($value === null) {
            $errors['type'] = 'error.choice';
        }
        self::fail($errors);

        return $value ?? DocumentType::Invoice;
    }

    /**
     * The required `id` parameter.
     *
     * @param array<string, mixed> $params
     *
     * @throws InvalidInputException
     */
    public static function id(array $params): string
    {
        $id = $params['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : throw InvalidInputException::field('id', 'error.required');
    }

    /**
     * The source of the `type` and `id` parameters.
     *
     * @param array<string, mixed> $params
     *
     * @throws InvalidInputException
     */
    public static function source(array $params): SourceRef
    {
        try {
            return new SourceRef(is_string($params['type'] ?? null) ? $params['type'] : '', is_string($params['id'] ?? null) ? $params['id'] : '');
        } catch (InvalidArgumentException) {
            throw InvalidInputException::field('source', 'error.reference');
        }
    }

    /**
     * The draft of a body and its source (create only).
     *
     * @param array<string, mixed> $body
     *
     * @throws InvalidInputException
     *
     * @return array{0: DraftInput, 1: ?SourceRef}
     */
    public static function draft(array $body, bool $update): array
    {
        $errors = self::unknown($body, $update ? array_values(array_diff(self::DRAFT, ['source'])) : self::DRAFT);
        $source = self::sourceRef($body, 'source', $errors);
        $ref    = self::customerRef($body, 'customer_ref', $errors);
        $cust   = array_key_exists('customer', $body) ? self::customer($body['customer'], $errors) : null;
        $curr   = self::optString($body, 'currency', $errors);
        if ($curr !== null && !Currency::isKnown($curr)) {
            $errors['currency'] = 'error.currency';
            $curr               = null;
        }
        $rate  = array_key_exists('rate', $body) && $body['rate'] !== null ? self::rate($body['rate'], $curr, $errors) : null;
        $lines = array_key_exists('lines', $body) ? self::lines($body['lines'], $errors) : null;
        $input = new DraftInput(
            $cust,
            $ref,
            self::optString($body, 'series_key', $errors),
            $curr,
            self::optString($body, 'locale', $errors),
            self::optDate($body, 'operation_date', $errors),
            self::optDate($body, 'due_date', $errors),
            self::optString($body, 'payment_terms', $errors),
            self::optString($body, 'customer_notes', $errors),
            self::optString($body, 'internal_notes', $errors),
            $rate,
            $lines,
            DocumentType::Invoice,
            $update && array_key_exists('operation_date', $body) && $body['operation_date'] === null,
            $update && array_key_exists('rate', $body) && $body['rate'] === null,
        );
        self::fail($errors);

        return [$input, $source];
    }

    /**
     * The issue options of a body.
     *
     * @param array<string, mixed> $body
     *
     * @throws InvalidInputException
     */
    public static function issue(array $body): IssueOptions
    {
        $errors  = self::unknown($body, ['confirm_over_invoicing']);
        $confirm = $body['confirm_over_invoicing'] ?? false;
        if (!is_bool($confirm)) {
            $errors['confirm_over_invoicing'] = 'error.boolean';
        }
        self::fail($errors);

        return new IssueOptions($confirm === true);
    }

    /**
     * The send input of a body.
     *
     * @param array<string, mixed> $body
     *
     * @throws InvalidInputException
     */
    public static function send(array $body): SendInput
    {
        $errors     = self::unknown($body, ['recipients', 'subject', 'body', 'locale']);
        $recipients = self::strings($body['recipients'] ?? null);
        if ($recipients === null) {
            $errors['recipients'] = 'error.recipients';
        }
        $input = new SendInput($recipients ?? [], self::optString($body, 'subject', $errors), self::optString($body, 'body', $errors), self::optString($body, 'locale', $errors));
        self::fail($errors);

        return $input;
    }

    /**
     * The filter of the parameters, or null when it cannot be built (the errors say why).
     *
     * @param array<string, mixed> $params
     * @param array<string, string> $errors
     */
    private static function filterOf(array $params, array &$errors): ?InvoiceFilter
    {
        $types      = self::enums($params, 'type', DocumentType::class, $errors);
        $lifecycles = self::enums($params, 'lifecycle', Lifecycle::class, $errors);
        $deliveries = self::enums($params, 'delivery', DeliveryStatus::class, $errors);
        $payments   = self::enums($params, 'payment', PaymentStatus::class, $errors);
        $overdue    = null;
        if (array_key_exists('overdue', $params)) {
            $overdue = match ($params['overdue']) {
                true, 'true', '1'   => true,
                false, 'false', '0' => false,
                default             => null,
            };
            if ($overdue === null) {
                $errors['overdue'] = 'error.boolean';
            }
        }
        $series = array_key_exists('series_key', $params) ? self::strings($params['series_key']) : [];
        if ($series === null) {
            $errors['series_key'] = 'error.series_key';
            $series               = [];
        }
        $currency = self::optString($params, 'currency', $errors);
        if ($currency !== null && !Currency::isKnown($currency)) {
            $errors['currency'] = 'error.currency';
        }
        $customer = self::customerRef($params, 'customer', $errors);
        $source   = self::sourceRef($params, 'source', $errors);
        $from     = self::optDate($params, 'from', $errors);
        $to       = self::optDate($params, 'to', $errors);
        $text     = self::optString($params, 'q', $errors);
        try {
            return new InvoiceFilter($types, $lifecycles, $deliveries, $payments, $overdue, $customer, $series, $from, $to, $currency, $source, $text);
        } catch (InvalidArgumentException) {
            $errors['series_key'] ??= 'error.series_key';

            return null;
        }
    }

    /**
     * The values of a repeatable enum parameter.
     *
     * @template E of BackedEnum
     *
     * @param array<string, mixed> $params
     * @param class-string<E> $enum
     * @param array<string, string> $errors
     *
     * @return list<E>
     */
    private static function enums(array $params, string $key, string $enum, array &$errors): array
    {
        if (!array_key_exists($key, $params)) {
            return [];
        }
        $out = [];
        foreach (self::strings($params[$key]) ?? [''] as $value) {
            $case = $enum::tryFrom($value);
            if ($case === null) {
                $errors[$key] = 'error.choice';
                continue;
            }
            $out[] = $case;
        }

        return $out;
    }

    /**
     * A typed customer.
     *
     * @param array<string, string> $errors
     */
    private static function customer(mixed $value, array &$errors): ?CustomerSnapshot
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors['customer'] = 'error.object';

            return null;
        }
        /** @var array<string, mixed> $value */
        $own = [];
        foreach (self::unknown($value, self::CUSTOMER) as $key => $error) {
            $errors['customer.' . $key] = $error;
        }
        $get = static function (string $key) use ($value, &$own): ?string {
            return self::optString($value, $key, $own);
        };
        $kind    = CustomerKind::tryFrom($get('kind') ?? 'business');
        $natural = $value['natural_person'] ?? false;
        if ($kind === null) {
            $own['kind'] = 'error.choice';
        }
        if (!is_bool($natural)) {
            $own['natural_person'] = 'error.boolean';
        }
        try {
            $country  = $get('country') ?? '';
            $taxId    = $get('tax_id');
            $snapshot = new CustomerSnapshot(
                $get('name') ?? '',
                new PostalAddress($country, $get('address_line1'), $get('address_line2'), $get('postal_code'), $get('city'), $get('region')),
                $taxId === null ? null : new TaxId($taxId, $country),
                $get('email'),
                $kind ?? CustomerKind::Business,
                $natural === true,
                false,
                $get('locale'),
            );
        } catch (InvalidArgumentException) {
            $own['_'] ??= 'error.customer';
            $snapshot = null;
        }
        foreach ($own as $key => $error) {
            $errors['customer' . ($key === '_' ? '' : '.' . $key)] = $error;
        }

        return $own === [] ? $snapshot : null;
    }

    /**
     * A typed rate (always `manual`; needs the body's currency).
     *
     * @param array<string, string> $errors
     */
    private static function rate(mixed $value, ?string $currency, array &$errors): ?ExchangeRate
    {
        if (!is_array($value) || count(self::unknown($value, ['per_eur', 'date'])) > 0 || $currency === null) {
            $errors['rate'] = $currency === null ? 'error.rate_currency' : 'error.rate';

            return null;
        }
        $perEur = $value['per_eur'] ?? null;
        $date   = $value['date'] ?? null;
        try {
            return ExchangeRate::fromDecimal(Currency::of($currency), is_int($perEur) ? (string) $perEur : (is_string($perEur) ? $perEur : ''), new DateImmutable(is_string($date) ? $date : ''), 'manual');
        } catch (InvalidArgumentException) {
            $errors['rate'] = 'error.rate';

            return null;
        }
    }

    /**
     * The lines of a body.
     *
     * @param array<string, string> $errors
     *
     * @return list<DraftLineInput>|null
     */
    private static function lines(mixed $value, array &$errors): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $errors['lines'] = 'error.list';

            return null;
        }
        $lines = [];
        foreach ($value as $n => $line) {
            $p = 'lines.' . $n . '.';
            if (!is_array($line) || ($line !== [] && array_is_list($line))) {
                $errors['lines.' . $n] = 'error.object';
                continue;
            }
            /** @var array<string, mixed> $line */
            $own = self::unknown($line, self::LINE);
            foreach (['quantity_e4', 'unit_price', 'tax_rate_e4'] as $key) {
                if (!is_int($line[$key] ?? null)) {
                    $own[$key] = 'error.integer';
                }
            }
            foreach (['discount_percent_e4', 'discount'] as $key) {
                if (array_key_exists($key, $line) && $line[$key] !== null && !is_int($line[$key])) {
                    $own[$key] = 'error.integer';
                }
            }
            $description = self::optString($line, 'description', $own);
            $category    = TaxCategory::tryFrom(self::optString($line, 'tax_category', $own) ?? 'standard');
            $supply      = SupplyKind::tryFrom(self::optString($line, 'supply_kind', $own) ?? 'services');
            $code        = self::optString($line, 'exemption_code', $own);
            $exemption   = $code === null ? null : ExemptionCode::tryFrom($code);
            foreach (['tax_category' => $category, 'supply_kind' => $supply] as $key => $parsed) {
                if ($parsed === null) {
                    $own[$key] = 'error.choice';
                }
            }
            if ($code !== null && $exemption === null) {
                $own['exemption_code'] = 'error.choice';
            }
            if ($description === null) {
                $own['description'] = 'error.required';
            }
            $reason = self::optString($line, 'exemption_reason', $own);
            $prod   = self::optString($line, 'product_ref', $own);
            $sku    = self::optString($line, 'sku', $own);
            $ref    = self::optString($line, 'source_line_ref', $own);
            foreach ($own as $key => $error) {
                $errors[$p . $key] = $error;
            }
            if ($own === [] && $description !== null && $category !== null && $supply !== null && is_int($line['quantity_e4']) && is_int($line['unit_price']) && is_int($line['tax_rate_e4'])) {
                $percent = $line['discount_percent_e4'] ?? null;
                $amount  = $line['discount'] ?? null;
                $lines[] = new DraftLineInput($description, $line['quantity_e4'], $line['unit_price'], $line['tax_rate_e4'], $category, $supply, is_int($percent) ? $percent : null, is_int($amount) ? $amount : null, $exemption, $reason, $prod, $sku, $ref);
            }
        }

        return $lines;
    }

    /**
     * A customer reference written `type:id`.
     *
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private static function customerRef(array $values, string $key, array &$errors): ?CustomerRef
    {
        $raw = self::optString($values, $key, $errors);
        try {
            return $raw === null ? null : CustomerRef::parse($raw);
        } catch (InvalidArgumentException) {
            $errors[$key] = 'error.reference';

            return null;
        }
    }

    /**
     * A source reference written `type:id`.
     *
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private static function sourceRef(array $values, string $key, array &$errors): ?SourceRef
    {
        $raw = self::optString($values, $key, $errors);
        try {
            return $raw === null ? null : SourceRef::parse($raw);
        } catch (InvalidArgumentException) {
            $errors[$key] = 'error.reference';

            return null;
        }
    }

    /**
     * An optional string (null when absent or null).
     *
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private static function optString(array $values, string $key, array &$errors): ?string
    {
        $value = $values[$key] ?? null;
        if ($value === null || is_string($value)) {
            return $value;
        }
        $errors[$key] = 'error.string';

        return null;
    }

    /**
     * An optional integer (a JSON integer, or a decimal string in a query).
     *
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private static function optInt(array $values, string $key, array &$errors): ?int
    {
        $value = $values[$key] ?? null;
        if ($value === null || is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]{1,6}\z/D', $value) === 1) {
            return (int) $value;
        }
        $errors[$key] = 'error.integer';

        return null;
    }

    /**
     * An optional `Y-m-d` date.
     *
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private static function optDate(array $values, string $key, array &$errors): ?DateImmutable
    {
        $value = self::optString($values, $key, $errors);
        if ($value === null) {
            return null;
        }
        try {
            return new DateImmutable($value);
        } catch (InvalidArgumentException) {
            $errors[$key] = 'error.date';

            return null;
        }
    }

    /**
     * One string or a list of strings as a list; null otherwise.
     *
     * @return list<string>|null
     */
    private static function strings(mixed $value): ?array
    {
        if (is_string($value)) {
            return [$value];
        }
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $one) {
            if (!is_string($one)) {
                return null;
            }
            $out[] = $one;
        }

        return $out;
    }

    /**
     * The unknown keys of an object.
     *
     * @param array<mixed> $values
     * @param list<string> $known
     *
     * @return array<string, string>
     */
    private static function unknown(array $values, array $known): array
    {
        $errors = [];
        foreach (array_keys($values) as $key) {
            if (!in_array($key, $known, true)) {
                $errors[(string) $key] = 'error.unknown_field';
            }
        }

        return $errors;
    }

    /**
     * Throws the collected errors.
     *
     * @param array<string, string> $errors
     *
     * @throws InvalidInputException
     */
    private static function fail(array $errors): void
    {
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
    }
}
