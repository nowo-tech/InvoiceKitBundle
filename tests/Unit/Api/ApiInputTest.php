<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Api;

use Closure;
use Nowo\InvoiceKitBundle\Api\ApiInput;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Strict parsing of API parameters and bodies.
 */
final class ApiInputTest extends TestCase
{
    public function testListQuery(): void
    {
        $query = ApiInput::listQuery([
            'type'     => 'invoice', 'lifecycle' => ['draft', 'issued'], 'delivery' => 'sent', 'payment' => 'unpaid', 'overdue' => 'true',
            'customer' => 'crm.company:c1', 'series_key' => ['a', 'b'], 'from' => '2026-01-01', 'to' => '2026-12-31', 'currency' => 'EUR',
            'source'   => 'crm.quote:q1', 'q' => 'acme', 'sort' => 'number', 'direction' => 'asc', 'page' => '2', 'per_page' => 50,
        ]);
        self::assertSame([DocumentType::Invoice], $query->filter->types);
        self::assertSame([Lifecycle::Draft, Lifecycle::Issued], $query->filter->lifecycles);
        self::assertTrue($query->filter->overdue);
        self::assertSame(['a', 'b'], $query->filter->seriesKeys);
        self::assertSame(2, $query->page);
        self::assertSame(50, $query->perPage);
        self::assertFalse(ApiInput::listQuery(['overdue' => false])->filter->overdue);
        self::assertSame(25, ApiInput::listQuery([])->perPage);
        self::assertSame(DocumentType::Invoice, ApiInput::type([]));
        self::assertSame(DocumentType::Proforma, ApiInput::type(['type' => 'proforma']));
        self::assertSame([], ApiInput::filter(['series_key' => []])->seriesKeys);
        self::assertSame('x', ApiInput::id(['id' => 'x']));
        self::assertSame('crm.quote:q1', ApiInput::source(['type' => 'crm.quote', 'id' => 'q1'])->toString());
    }

    /**
     * @param Closure(): mixed $parse
     * @param array<string, string> $expected
     */
    #[DataProvider('invalid')]
    public function testInvalid(Closure $parse, array $expected): void
    {
        try {
            $parse();
            self::fail('No error.');
        } catch (InvalidInputException $e) {
            foreach ($expected as $key => $value) {
                self::assertSame($value, $e->errors[$key] ?? null, $key . ' in ' . json_encode($e->errors));
            }
        }
    }

    /**
     * @return iterable<string, array{0: Closure(): mixed, 1: array<string, string>}>
     */
    public static function invalid(): iterable
    {
        yield 'list values' => [static fn (): mixed => ApiInput::listQuery(['nope' => 1, 'sort' => 'x', 'direction' => 'up', 'page' => 0, 'per_page' => 7, 'overdue' => 'maybe', 'currency' => 'XXX', 'customer' => 'bad', 'from' => '2026-02-30', 'q' => 5, 'lifecycle' => ['nope'], 'series_key' => [1]]), ['nope' => 'error.unknown_field', 'sort' => 'error.sort', 'direction' => 'error.direction', 'page' => 'error.page', 'per_page' => 'error.per_page', 'overdue' => 'error.boolean', 'currency' => 'error.currency', 'customer' => 'error.reference', 'from' => 'error.date', 'q' => 'error.string', 'lifecycle' => 'error.choice', 'series_key' => 'error.series_key']];
        yield 'source ref' => [static fn (): mixed => ApiInput::filter(['source' => 'bad']), ['source' => 'error.reference']];
        yield 'page type' => [static fn (): mixed => ApiInput::listQuery(['page' => 'x']), ['page' => 'error.integer']];
        yield 'bad series key' => [static fn (): mixed => ApiInput::filter(['series_key' => 'Not Valid']), ['series_key' => 'error.series_key']];
        yield 'enum not string' => [static fn (): mixed => ApiInput::filter(['delivery' => 5]), ['delivery' => 'error.choice']];
        yield 'type' => [static fn (): mixed => ApiInput::type(['type' => 'nope', 'x' => 1]), ['type' => 'error.choice', 'x' => 'error.unknown_field']];
        yield 'id' => [static fn (): mixed => ApiInput::id([]), ['id' => 'error.required']];
        yield 'source' => [static fn (): mixed => ApiInput::source(['type' => 'Bad', 'id' => 'x']), ['source' => 'error.reference']];
        yield 'draft keys' => [static fn (): mixed => ApiInput::draft(['source' => 'x:1', 'zzz' => 1, 'currency' => 'XXX', 'customer' => [1], 'lines' => 'x'], true), ['source' => 'error.unknown_field', 'zzz' => 'error.unknown_field', 'currency' => 'error.currency', 'customer' => 'error.object', 'lines' => 'error.list']];
        yield 'rate without currency' => [static fn (): mixed => ApiInput::draft(['rate' => ['per_eur' => '1.1', 'date' => '2026-01-01']], false), ['rate' => 'error.rate_currency']];
        yield 'rate bad' => [static fn (): mixed => ApiInput::draft(['currency' => 'USD', 'rate' => ['per_eur' => 1.1, 'date' => '2026-01-01']], false), ['rate' => 'error.rate']];
        yield 'rate keys' => [static fn (): mixed => ApiInput::draft(['currency' => 'USD', 'rate' => ['x' => 1]], false), ['rate' => 'error.rate']];
        yield 'customer fields' => [static fn (): mixed => ApiInput::draft(['customer' => ['name' => 'A', 'country' => 'ES', 'kind' => 'x', 'natural_person' => 'y', 'foo' => 1]], false), ['customer.kind' => 'error.choice', 'customer.natural_person' => 'error.boolean', 'customer.foo' => 'error.unknown_field']];
        yield 'customer rule' => [static fn (): mixed => ApiInput::draft(['customer' => ['name' => 'A', 'country' => 'Spain']], false), ['customer' => 'error.customer']];
        yield 'line fields' => [static fn (): mixed => ApiInput::draft(['lines' => [['quantity_e4' => '1', 'unit_price' => 1, 'tax_rate_e4' => 0, 'discount' => '5', 'tax_category' => 'x', 'supply_kind' => 'x', 'exemption_code' => 'E9', 'foo' => 1], [1]]], false), ['lines.0.quantity_e4' => 'error.integer', 'lines.0.discount' => 'error.integer', 'lines.0.tax_category' => 'error.choice', 'lines.0.supply_kind' => 'error.choice', 'lines.0.exemption_code' => 'error.choice', 'lines.0.description' => 'error.required', 'lines.0.foo' => 'error.unknown_field', 'lines.1' => 'error.object']];
        yield 'issue' => [static fn (): mixed => ApiInput::issue(['confirm_over_invoicing' => 'yes', 'x' => 1]), ['confirm_over_invoicing' => 'error.boolean', 'x' => 'error.unknown_field']];
        yield 'send' => [static fn (): mixed => ApiInput::send(['recipients' => 'not-a-list-but-ok', 'subject' => 1]), ['subject' => 'error.string']];
        yield 'send recipients' => [static fn (): mixed => ApiInput::send(['recipients' => [1]]), ['recipients' => 'error.recipients']];
    }

    public function testDraft(): void
    {
        [$input, $source] = ApiInput::draft([
            'source'         => 'crm.quote:q1',
            'customer'       => ['name' => 'Buyer', 'country' => 'ES', 'tax_id' => 'B1', 'kind' => 'consumer', 'natural_person' => true, 'locale' => 'es', 'city' => 'Madrid'],
            'customer_ref'   => 'crm.company:c1',
            'series_key'     => 'default',
            'currency'       => 'USD',
            'locale'         => 'en',
            'due_date'       => '2026-12-01',
            'operation_date' => '2026-11-01',
            'payment_terms'  => 'Net 30',
            'customer_notes' => 'Thanks',
            'internal_notes' => 'x',
            'rate'           => ['per_eur' => '1.0842', 'date' => '2026-11-28'],
            'lines'          => [['description' => 'A', 'quantity_e4' => 10000, 'unit_price' => 500, 'tax_rate_e4' => 0, 'tax_category' => 'exempt', 'supply_kind' => 'goods', 'discount_percent_e4' => 1000, 'exemption_code' => 'E1', 'exemption_reason' => 'Art 20', 'product_ref' => 'p', 'sku' => 's', 'source_line_ref' => 'l']],
        ], false);
        self::assertSame('crm.quote:q1', $source?->toString());
        self::assertSame(CustomerKind::Consumer, $input->customer?->kind);
        $rate = $input->rate;
        self::assertNotNull($rate);
        self::assertSame('manual', $rate->source);
        self::assertSame(1_084_200, $rate->perEurE6);
        self::assertNotNull($input->lines);
        self::assertSame(TaxCategory::Exempt, $input->lines[0]->taxCategory);
        self::assertSame(ExemptionCode::E1, $input->lines[0]->exemptionCode);
        [$update] = ApiInput::draft(['operation_date' => null, 'rate' => null, 'currency' => 'JPY', 'lines' => []], true);
        self::assertTrue($update->clearOperationDate);
        self::assertTrue($update->clearRate);
        [$intRate] = ApiInput::draft(['currency' => 'USD', 'rate' => ['per_eur' => 2, 'date' => '2026-11-28']], false);
        self::assertSame(2_000_000, $intRate->rate?->perEurE6);
        self::assertTrue(ApiInput::issue(['confirm_over_invoicing' => true])->confirmOverInvoicing);
        self::assertSame(['a@example.com'], ApiInput::send(['recipients' => 'a@example.com', 'locale' => 'es'])->recipients);
    }
}
