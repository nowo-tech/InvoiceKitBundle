<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Application;

use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Support\IssuerSnapshot;
use Nowo\InvoiceKitBundle\Application\Support\LineRules;
use Nowo\InvoiceKitBundle\Application\Support\Pricing;
use Nowo\InvoiceKitBundle\Application\Support\SeriesCatalogue;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSeriesProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\TaxRateOption;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use PHPUnit\Framework\TestCase;

final class SupportTest extends TestCase
{
    public function testLineRulesReportEveryProblem(): void
    {
        $catalogue = [new TaxRateOption(210_000, 'rate.general')];
        try {
            LineRules::check([
                new DraftLineInput("bad\nline", 0, LineRules::MAX_PRICE + 1, 210_000, discountPercentE4: 1, discountMinor: 1),
                new DraftLineInput('ok', 10_000, 100, 210_000, discountPercentE4: 2_000_000, productRef: "x\ny"),
                new DraftLineInput('ok', 10_000, 100, 210_000, discountMinor: 101, sku: "a\tb"),
                new DraftLineInput('ok', 99_999_999_999, LineRules::MAX_PRICE, 210_000, discountMinor: 1, sourceLineRef: ''),
                new DraftLineInput('ok', 10_000, 100, 0, TaxCategory::Exempt),
                new DraftLineInput('ok', 10_000, 100, 0, TaxCategory::NotSubject),
                new DraftLineInput('ok', 10_000, 100, 2_000_000),
                new DraftLineInput('ok', 10_000, 100, 100_000),
            ], 3, $catalogue);
            self::fail('Invalid input expected.');
        } catch (InvalidInputException $e) {
            self::assertSame([
                'lines'                    => 'error.too_many_lines',
                'lines.0.description'      => 'error.line_description',
                'lines.0.quantity'         => 'error.quantity',
                'lines.0.unit_price'       => 'error.unit_price',
                'lines.0.discount'         => 'error.discount_both',
                'lines.1.discount'         => 'error.discount',
                'lines.1.productRef'       => 'error.reference',
                'lines.2.discount'         => 'error.discount',
                'lines.2.sku'              => 'error.reference',
                'lines.3.discount'         => 'error.discount',
                'lines.3.sourceLineRef'    => 'error.reference',
                'lines.4.exemption_code'   => 'error.exemption_code',
                'lines.4.exemption_reason' => 'error.exemption_reason',
                'lines.5.tax_category'     => 'error.tax_category',
                'lines.6.tax_rate'         => 'error.tax_rate',
                'lines.7.tax_rate'         => 'error.tax_rate_unknown',
            ], $e->errors);
        }
        LineRules::check([new DraftLineInput('ok', 10_000, 100, 210_000, discountMinor: 50), new DraftLineInput('ex', 10_000, 100, 0, TaxCategory::Exempt, exemptionCode: ExemptionCode::E1, exemptionReason: 'Art. 20')], 10, $catalogue);
        LineRules::check([new DraftLineInput('ok', 10_000, 100, 123_400)], 10, []);
        $exempt = LineRules::input(new DraftLineInput('ex', 10_000, 100, 210_000, TaxCategory::Exempt, exemptionCode: ExemptionCode::E1, exemptionReason: 'r'));
        self::assertSame(0, $exempt->taxRateE4);
        self::assertSame(ExemptionCode::E1, $exempt->exemptionCode);
    }

    public function testPricingRefusesOverflow(): void
    {
        [$scenario] = Pricing::price(null, null, [new LineInput(10_000, 100, 210_000)], 'EUR', 2, null);
        self::assertSame(TaxScenario::Domestic, $scenario);
        $this->expectException(InvalidInputException::class);
        Pricing::price(null, null, [new LineInput(99_999_999_999, 10_000_000_000_000, 210_000)], 'EUR', 2, null);
    }

    public function testSeriesCatalogueRules(): void
    {
        $provider = new class implements InvoiceSeriesProviderInterface {
            public function seriesFor(TenantRef $tenant, DocumentType $type): array
            {
                return [
                    new InvoiceSeries(DocumentType::Invoice, 'a', 'A', 'A{NUM}'),
                    new InvoiceSeries(DocumentType::Invoice, 'b', 'B', 'B{NUM}'),
                    new InvoiceSeries(DocumentType::Invoice, 'b', 'B2', 'C{NUM}'),
                    new InvoiceSeries(DocumentType::Proforma, 'p', 'P', 'P{NUM}'),
                ];
            }

            public function defaultSeriesKey(TenantRef $tenant, DocumentType $type): string
            {
                return 'b';
            }
        };
        $catalogue = new SeriesCatalogue($provider, []);
        $tenant    = TenantRef::default();
        self::assertSame(['b', 'a'], array_map(static fn (InvoiceSeries $s): string => $s->key, $catalogue->all($tenant, DocumentType::Invoice)));
        self::assertSame('B', $catalogue->resolve($tenant, DocumentType::Invoice, null)->label);
        self::assertSame(['a', 'b'], array_map(static fn (InvoiceSeries $s): string => $s->key, $catalogue->catalogue($tenant, DocumentType::Invoice)));
        self::assertSame('F{YYYY}-{NUM:5}', $catalogue->all($tenant, DocumentType::Rectifying)[0]->format);
        // The fallback series is named, never labelled with its format.
        self::assertSame('Rectifying', $catalogue->all($tenant, DocumentType::Rectifying)[0]->label);
        self::assertSame('Rectificativas', (new SeriesCatalogue($provider, [], ['rectifying' => 'Rectificativas']))->all($tenant, DocumentType::Rectifying)[0]->label);
        $this->expectException(InvalidInputException::class);
        $catalogue->resolve($tenant, DocumentType::Invoice, 'zzz');
    }

    public function testIssuerSnapshotSkipsBrokenFields(): void
    {
        $profile = IssuerSnapshot::profile(['country' => 'es', 'tax_id' => "\n", 'payment_terms' => 'x', 'withholding_e4' => '150000'], null);
        self::assertNull($profile->address);
        self::assertNull($profile->taxId);
        self::assertSame(30, $profile->paymentTermsDays);
        self::assertSame(150_000, $profile->defaultWithholding?->e4);
    }
}
