<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Tax;

use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxIdKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Tax\BuiltInTaxIdValidator;
use Nowo\InvoiceKitBundle\Domain\Tax\BundledTaxRateCatalogue;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxRuleResolver;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaxRulesTest extends TestCase
{
    public function testScenarios(): void
    {
        self::assertSame(TaxScenario::Domestic, TaxRuleResolver::scenario(null, new PostalAddress('US')));
        self::assertSame(TaxScenario::Domestic, TaxRuleResolver::scenario('ES', new PostalAddress('ES', null, null, '28001')));
        self::assertSame(TaxScenario::Export, TaxRuleResolver::scenario('ES', new PostalAddress('US')));
        self::assertSame(TaxScenario::Export, TaxRuleResolver::scenario('ES', new PostalAddress('ES', null, null, '35001')));
        self::assertSame(TaxScenario::Export, TaxRuleResolver::scenario('ES', new PostalAddress('ES', null, null, '52001')));
        self::assertSame(TaxScenario::Domestic, TaxRuleResolver::scenario('ES', new PostalAddress('DE')));
        self::assertSame(TaxScenario::Domestic, TaxRuleResolver::scenario('US', new PostalAddress('US')));
        self::assertSame(TaxScenario::Export, TaxRuleResolver::scenario('US', new PostalAddress('CA')));
        self::assertTrue(TaxRuleResolver::insideEuVatArea('ES', null));
        self::assertFalse(TaxRuleResolver::insideEuVatArea('GB', null));
    }

    public function testApplyAndMentions(): void
    {
        $goods    = new LineInput(10_000, 100, 210_000, supplyKind: SupplyKind::Goods);
        $services = new LineInput(10_000, 100, 210_000);
        self::assertSame($goods, TaxRuleResolver::apply(TaxScenario::Domestic, $goods));
        $exportGoods    = TaxRuleResolver::apply(TaxScenario::Export, $goods);
        $exportServices = TaxRuleResolver::apply(TaxScenario::Export, $services);
        self::assertSame(TaxCategory::Exempt, $exportGoods->category);
        self::assertSame(ExemptionCode::E2, $exportGoods->exemptionCode);
        self::assertSame(TaxCategory::NotSubject, $exportServices->category);
        self::assertSame(0, $exportServices->taxRateE4);
        self::assertSame(['mention.export_goods', 'mention.export_services'], TaxRuleResolver::mentions(TaxScenario::Export, [$exportGoods, $exportServices, $exportGoods]));
        $exempt = new LineInput(10_000, 100, 0, TaxCategory::Exempt, exemptionCode: ExemptionCode::E1);
        self::assertSame(['mention.exempt.E1'], TaxRuleResolver::mentions(TaxScenario::Domestic, [$services, $exempt, $exempt]));
        self::assertSame([], TaxRuleResolver::mentions(TaxScenario::Domestic, [new LineInput(10_000, 100, 0, TaxCategory::Exempt)]));
    }

    public function testCatalogue(): void
    {
        $catalogue = new BundledTaxRateCatalogue();
        self::assertCount(4, $catalogue->rates('ES', new DateImmutable('2026-01-01')));
        self::assertSame([], $catalogue->rates('FR', new DateImmutable('2026-01-01')));
    }

    /**
     * @return iterable<string, array{string, string, bool, ?TaxIdKind, ?string}>
     */
    public static function taxIds(): iterable
    {
        yield 'nif' => ['12345678Z', 'ES', true, TaxIdKind::EsNif, null];
        yield 'nif prefixed' => ['ES12345678Z', 'ES', true, TaxIdKind::EsNif, null];
        yield 'nif bad letter' => ['12345678A', 'ES', false, null, 'error.tax_id_checksum'];
        yield 'nie' => ['X1234567L', 'ES', true, TaxIdKind::EsNie, null];
        yield 'nie bad' => ['X1234567A', 'ES', false, null, 'error.tax_id_checksum'];
        yield 'cif digit' => ['A58818501', 'ES', true, TaxIdKind::EsCif, null];
        yield 'cif digit refused letter' => ['A5881850A', 'ES', false, null, 'error.tax_id_checksum'];
        yield 'cif letter' => ['P5881850A', 'ES', true, TaxIdKind::EsCif, null];
        yield 'cif letter refused digit' => ['P58818501', 'ES', false, null, 'error.tax_id_checksum'];
        yield 'cif either digit' => ['C58818501', 'ES', true, TaxIdKind::EsCif, null];
        yield 'cif either letter' => ['C5881850A', 'ES', true, TaxIdKind::EsCif, null];
        yield 'cif bad' => ['B58818502', 'ES', false, null, 'error.tax_id_checksum'];
        yield 'es format' => ['HELLO', 'ES', false, null, 'error.tax_id_format'];
        yield 'de vat' => ['DE123456789', 'DE', true, TaxIdKind::EuVat, null];
        yield 'de vat no prefix' => ['123456789', 'DE', true, TaxIdKind::EuVat, null];
        yield 'de vat bad' => ['DE12345', 'DE', false, null, 'error.tax_id_format'];
        yield 'greece' => ['EL123456789', 'GR', true, TaxIdKind::EuVat, null];
        yield 'free text' => ['ABN 123', 'AU', true, TaxIdKind::Other, null];
        yield 'invalid chars' => ["\x01", 'AU', false, null, 'error.tax_id_format'];
    }

    #[DataProvider('taxIds')]
    public function testTaxIds(string $value, string $country, bool $valid, ?TaxIdKind $kind, ?string $reason): void
    {
        $check = (new BuiltInTaxIdValidator())->validate($value, $country);
        self::assertSame($valid, $check->valid);
        self::assertSame($kind, $check->taxId?->kind);
        self::assertSame($reason, $check->reason);
    }
}
