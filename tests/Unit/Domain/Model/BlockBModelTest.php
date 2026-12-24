<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Model;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\InvoiceKitBundle\Application\Support\Pricing;
use Nowo\InvoiceKitBundle\Application\Support\TaxOptions;
use Nowo\InvoiceKitBundle\Application\Support\ViesCheck;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Enum\ViesStatus;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceViesCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Tax\InvoiceTotalsCalculator;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxRuleResolver;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceNumber;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TaxRateOption;
use Nowo\InvoiceKitBundle\Domain\Value\ViesResult;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\NullViesChecker;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

/**
 * Block B on the aggregate and the tax rules: the rectification record and its cumulative limit, the pro-forma moves,
 * the VIES answer, the tax choices, the reverse charge, the withholding and the recargo options.
 */
final class BlockBModelTest extends TestCase
{
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-24 10:00:00', new DateTimeZone('UTC'));
    }

    private static function invoice(DocumentType $type = DocumentType::Invoice, string $id = '0193a0b4-1111-7aaa-8bbb-123456789abc'): Invoice
    {
        $invoice = new Invoice($id, 'default', $type->value, 'default', 'F', 'EUR', 2, 'es', 'alice', self::now());
        $invoice->changeCustomer(null, self::customer(), self::now());

        return $invoice;
    }

    private static function customer(string $country = 'ES', bool $recargo = false, CustomerKind $kind = CustomerKind::Business): CustomerSnapshot
    {
        return new CustomerSnapshot('Buyer', new PostalAddress($country, 'L1', null, '28001', 'City'), new TaxId('B58818501', $country), null, $kind, equivalenceSurcharge: $recargo);
    }

    private static function issue(Invoice $invoice, int $price = 10_000): Invoice
    {
        $totals = InvoiceTotalsCalculator::compute([new LineInput(10_000, $price, 210_000)]);
        $invoice->issue(new InvoiceNumber('F2026-1', 'default', 'F2026-#', 1), new InvoiceSeries($invoice->getDocumentType(), 'default', 'F', 'F{YYYY}-{NUM}'), new DateImmutable('2026-12-24'), 'alice', ['legal_name' => 'S'], null, null, TaxScenario::Domestic, $totals, self::now());

        return $invoice;
    }

    public function testRectificationRecordAndCumulativeLimit(): void
    {
        $original = self::issue(self::invoice());
        self::assertSame(12_100, $original->getOutstandingMinor());
        self::assertTrue($original->allows(InvoiceAction::Rectify));
        self::assertSame(Lifecycle::RectifiedPartially, $original->recordRectification(-4_840, false, self::now()));
        self::assertSame(7_260, $original->getOutstandingMinor());
        self::assertTrue($original->allows(InvoiceAction::Rectify));
        try {
            $original->recordRectification(-8_470, false, self::now());
            self::fail('The cumulative limit is the original total.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::RECTIFICATION_LIMIT, $e->inputCode);
            self::assertSame(['lines' => 'error.rectification_limit'], $e->errors);
        }
        // The remainder exactly: the original is voided and nothing is outstanding.
        self::assertSame(Lifecycle::Voided, $original->recordRectification(-7_260, false, self::now()));
        self::assertSame(0, $original->getOutstandingMinor());
        self::assertFalse($original->allows(InvoiceAction::Rectify));
        $this->expectException(InvoiceLockedException::class);
        $original->recordRectification(-1, false, self::now());
    }

    public function testFullRectificationVoidsAndADraftIsNotRectifiable(): void
    {
        $original = self::issue(self::invoice());
        self::assertTrue($original->isFullyRectifiable());
        self::assertSame(PaymentStatus::Unpaid, $original->getPaymentStatus());
        self::assertSame(12_100, $original->invoicedMinor());
        self::assertSame(Lifecycle::Voided, $original->recordRectification(-12_100, true, self::now()));
        // Annulled, not paid: it keeps `unpaid` and leaves the payment buckets; nothing invoiced against a source.
        self::assertSame(PaymentStatus::Unpaid, $original->getPaymentStatus());
        self::assertFalse($original->isPayable());
        self::assertFalse(self::issue(self::invoice(DocumentType::Proforma))->isPayable());
        self::assertSame(0, $original->invoicedMinor());
        self::assertSame(0, self::invoice(DocumentType::Proforma)->invoicedMinor());
        $this->expectException(InvoiceLockedException::class);
        self::invoice()->recordRectification(-1, false, self::now());
    }

    public function testRectifyingDraftKeepsItsReference(): void
    {
        $draft = self::invoice(DocumentType::Rectifying);
        $draft->markRectifying('0193a0b4-2222-7aaa-8bbb-123456789abc', 'F2026-1', new DateImmutable('2026-12-01'), RectificationKind::Full, RectificationCause::R2, TaxScenario::IntraEuB2b, self::now());
        self::assertSame('0193a0b4-2222-7aaa-8bbb-123456789abc', $draft->getRectifiesInvoiceId());
        self::assertSame('F2026-1', $draft->getRectifiedNumber());
        self::assertSame('2026-12-01', $draft->getRectifiedIssueDate()?->value);
        self::assertSame(RectificationKind::Full, $draft->getRectificationKind());
        self::assertSame(RectificationCause::R2, $draft->getRectificationCause());
        self::assertSame(TaxScenario::IntraEuB2b, $draft->getTaxScenario());
        self::assertSame('I', RectificationKind::Full->verifactuType());
        self::assertSame('I', RectificationKind::Differences->verifactuType());
        // A rectifying invoice is never collected itself; it cannot be rectified (v1).
        self::issue($draft, -10_000);
        self::assertSame(0, $draft->getOutstandingMinor());
        self::assertFalse($draft->allows(InvoiceAction::Rectify));
        $this->expectException(InvoiceLockedException::class);
        self::invoice()->markRectifying('x', 'F', new DateImmutable('2026-12-01'), RectificationKind::Full, RectificationCause::R1, TaxScenario::Domestic, self::now());
    }

    public function testProformaConversionAndWithdrawal(): void
    {
        $proforma = self::issue(self::invoice(DocumentType::Proforma));
        self::assertSame(0, $proforma->getOutstandingMinor());
        self::assertTrue($proforma->allows(InvoiceAction::Convert));
        self::assertTrue($proforma->allows(InvoiceAction::Withdraw));
        self::assertFalse($proforma->allows(InvoiceAction::Rectify));
        $proforma->markConverted('0193a0b4-3333-7aaa-8bbb-123456789abc', self::now());
        self::assertSame(Lifecycle::Converted, $proforma->getLifecycle());
        self::assertSame('0193a0b4-3333-7aaa-8bbb-123456789abc', $proforma->getConvertedInvoiceId());
        self::assertFalse($proforma->allows(InvoiceAction::Withdraw));
        try {
            $proforma->markConverted('again', self::now());
            self::fail('A converted pro-forma is not converted twice.');
        } catch (InvoiceLockedException) {
        }
        $other = self::issue(self::invoice(DocumentType::Proforma));
        $other->withdraw(self::now());
        self::assertSame(Lifecycle::Withdrawn, $other->getLifecycle());
        self::assertFalse($other->allows(InvoiceAction::Send));
        $draft = self::invoice();
        $draft->linkProforma('p1', self::now());
        self::assertSame('p1', $draft->getProformaId());
        $this->expectException(InvoiceLockedException::class);
        self::issue(self::invoice())->withdraw(self::now());
    }

    public function testLifecycleTablePerType(): void
    {
        self::assertTrue(Lifecycle::Issued->allowsFor(DocumentType::Invoice, InvoiceAction::Rectify));
        self::assertTrue(Lifecycle::RectifiedPartially->allowsFor(DocumentType::Invoice, InvoiceAction::Rectify));
        self::assertFalse(Lifecycle::Issued->allowsFor(DocumentType::Rectifying, InvoiceAction::Rectify));
        self::assertFalse(Lifecycle::Issued->allowsFor(DocumentType::Proforma, InvoiceAction::Rectify));
        self::assertFalse(Lifecycle::Issued->allowsFor(DocumentType::Invoice, InvoiceAction::Convert));
        self::assertTrue(Lifecycle::Issued->allowsFor(DocumentType::Proforma, InvoiceAction::Withdraw));
        self::assertFalse(Lifecycle::Converted->allowsFor(DocumentType::Proforma, InvoiceAction::Convert));
        self::assertFalse(Lifecycle::Draft->allowsFor(DocumentType::Proforma, InvoiceAction::Convert));
        self::assertTrue(Lifecycle::Draft->allowsFor(DocumentType::Rectifying, InvoiceAction::Edit));
    }

    public function testViesAndTaxChoices(): void
    {
        $draft = self::invoice();
        self::assertNull($draft->getVies());
        self::assertFalse($draft->appliesReverseCharge());
        $draft->recordVies(new ViesResult(ViesStatus::Valid, 'c-1', self::now()), false, self::now());
        self::assertSame(ViesStatus::Valid, $draft->getVies()?->status);
        self::assertSame('c-1', $draft->getVies()->consultationId);
        self::assertTrue($draft->appliesReverseCharge());
        self::assertFalse($draft->isViesOverridden());
        $draft->recordVies(ViesResult::unavailable(self::now()), true, self::now());
        self::assertTrue($draft->isViesOverridden());
        self::assertTrue($draft->appliesReverseCharge());
        self::assertFalse(ViesResult::unavailable(self::now())->isValid());
        $draft->recordVies(null, true, self::now());
        self::assertNull($draft->getVies());
        self::assertFalse($draft->isViesOverridden());

        self::assertFalse($draft->appliesRecargo());
        $draft->changeTaxChoices(150_000, true, self::now());
        self::assertSame(150_000, $draft->getWithholdingChoiceE4());
        self::assertTrue($draft->getRecargoOverride());
        self::assertTrue($draft->appliesRecargo());
        $draft->changeTaxChoices(null, null, self::now());
        $draft->changeCustomer(null, self::customer('ES', true), self::now());
        self::assertNull($draft->getRecargoOverride());
        self::assertTrue($draft->appliesRecargo());
        $issued = self::issue(self::invoice());
        $this->expectException(InvoiceLockedException::class);
        $issued->changeTaxChoices(null, null, self::now());
    }

    public function testReverseChargeRules(): void
    {
        $fr = new PostalAddress('FR', 'L1', null, '75001', 'Paris');
        self::assertSame(TaxScenario::Domestic, TaxRuleResolver::scenario('ES', $fr));
        self::assertSame(TaxScenario::IntraEuB2b, TaxRuleResolver::scenario('ES', $fr, true));
        self::assertSame(TaxScenario::Domestic, TaxRuleResolver::scenario('ES', new PostalAddress('ES', 'L1', null, '28001', 'Madrid'), true));
        self::assertTrue(TaxRuleResolver::needsVies('ES', $fr, true, true));
        self::assertFalse(TaxRuleResolver::needsVies('ES', $fr, false, true));
        self::assertFalse(TaxRuleResolver::needsVies('ES', $fr, true, false));
        self::assertFalse(TaxRuleResolver::needsVies(null, $fr, true, true));
        self::assertFalse(TaxRuleResolver::needsVies('ES', new PostalAddress('ES', 'L1', null, '35001', 'Las Palmas'), true, true));
        self::assertFalse(TaxRuleResolver::needsVies('ES', new PostalAddress('US', 'L1', null, '10001', 'NY'), true, true));
        self::assertTrue(TaxRuleResolver::offersWithholding('ES', new PostalAddress('ES', 'L1', null, '28001', 'Madrid'), true));
        self::assertFalse(TaxRuleResolver::offersWithholding('ES', new PostalAddress('ES', 'L1', null, '28001', 'Madrid'), false));
        self::assertFalse(TaxRuleResolver::offersWithholding('ES', $fr, true));
        self::assertFalse(TaxRuleResolver::offersWithholding('FR', null, true));

        $goods    = TaxRuleResolver::apply(TaxScenario::IntraEuB2b, new LineInput(10_000, 10_000, 210_000, supplyKind: SupplyKind::Goods));
        $services = TaxRuleResolver::apply(TaxScenario::IntraEuB2b, new LineInput(10_000, 10_000, 210_000));
        self::assertSame([TaxCategory::ReverseCharge, 0, ExemptionCode::E5], [$goods->category, $goods->taxRateE4, $goods->exemptionCode]);
        self::assertSame([TaxCategory::ReverseCharge, 0, null], [$services->category, $services->taxRateE4, $services->exemptionCode]);
        self::assertSame(['mention.intra_eu_goods', 'mention.reverse_charge'], TaxRuleResolver::mentions(TaxScenario::IntraEuB2b, [$goods, $services, $services]));
        $groups = InvoiceTotalsCalculator::compute([$goods, $services])->groups;
        self::assertSame(['N2', 'E5'], [$groups[0]->qualification(), $groups[1]->qualification()]);
    }

    public function testAFullRectificationOfARectifiedOriginalIsRefused(): void
    {
        // An increase first (+10.00 gross): a full one would void the original with 12.10 still owed.
        $original = self::issue(self::invoice());
        self::assertSame(Lifecycle::RectifiedPartially, $original->recordRectification(1_210, false, self::now()));
        self::assertSame(13_310, $original->getOutstandingMinor());
        self::assertFalse($original->isFullyRectifiable());
        try {
            $original->recordRectification(-12_100, true, self::now());
            self::fail('A full rectifying invoice negates an original never rectified.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::RECTIFICATION_LIMIT, $e->inputCode);
            self::assertSame(['kind' => 'error.rectification_full_partial'], $e->errors);
        }
        self::assertSame(Lifecycle::RectifiedPartially, $original->getLifecycle());
        // An increase and its exact reverse net to 0 but leave the original rectified: still refused.
        $other = self::issue(self::invoice());
        $other->recordRectification(1_210, false, self::now());
        $other->recordRectification(-1_210, false, self::now());
        self::assertSame(0, $other->getRectifiedTotalMinor());
        self::assertFalse($other->isFullyRectifiable());
        self::assertSame(PaymentStatus::Unpaid, $other->getPaymentStatus());
    }

    public function testThePaymentStatusMovesOnlyOnceSomethingWasPaid(): void
    {
        // Block D sets the paid amount; the rectification then settles or over-settles it.
        $paid = new ReflectionProperty(Invoice::class, 'paidMinor');
        $one  = self::issue(self::invoice());
        self::assertTrue($one->isPayable());
        $paid->setValue($one, 2_100);
        self::assertSame(Lifecycle::RectifiedPartially, $one->recordRectification(-10_000, false, self::now()));
        self::assertSame(0, $one->getOutstandingMinor());
        self::assertSame(PaymentStatus::Paid, $one->getPaymentStatus());
        $two = self::issue(self::invoice());
        $paid->setValue($two, 1_000);
        $two->recordRectification(-12_100, true, self::now());
        self::assertSame(-1_000, $two->getOutstandingMinor());
        self::assertSame(PaymentStatus::Refundable, $two->getPaymentStatus());
    }

    public function testMentionsPerIssuerCountry(): void
    {
        $goods    = TaxRuleResolver::apply(TaxScenario::IntraEuB2b, new LineInput(10_000, 100, 210_000, supplyKind: SupplyKind::Goods));
        $export   = TaxRuleResolver::apply(TaxScenario::Export, new LineInput(10_000, 100, 210_000, supplyKind: SupplyKind::Goods));
        $services = TaxRuleResolver::apply(TaxScenario::Export, new LineInput(10_000, 100, 210_000));
        $exempt   = new LineInput(10_000, 100, 0, TaxCategory::Exempt, exemptionCode: ExemptionCode::E1);
        self::assertSame(['mention.intra_eu_goods'], TaxRuleResolver::mentions(TaxScenario::IntraEuB2b, [$goods]));
        self::assertSame(['mention.intra_eu_goods'], TaxRuleResolver::mentions(TaxScenario::IntraEuB2b, [$goods], null));
        // A French issuer cites the Directive only.
        self::assertSame(['mention.eu.intra_eu_goods'], TaxRuleResolver::mentions(TaxScenario::IntraEuB2b, [$goods], 'FR'));
        self::assertSame(['mention.eu.export_goods', 'mention.eu.export_services'], TaxRuleResolver::mentions(TaxScenario::Export, [$export, $services], 'FR'));
        self::assertSame(['mention.eu.exempt'], TaxRuleResolver::mentions(TaxScenario::Domestic, [$exempt], 'FR'));
    }

    public function testTaxChoicesAndTheRecargoRegime(): void
    {
        $catalogue = [new TaxRateOption(210_000, 'general', 52_000)];
        $issuer    = new IssuerProfile('S', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'L', null, '28013', 'Madrid'), defaultWithholding: new Percent(150_000));
        // The draft's withholding choice is kept apart from the applied rate.
        $draft = self::invoice();
        $draft->changeTaxChoices(70_000, true, self::now());
        self::assertSame(70_000, $draft->getWithholdingChoiceE4());
        self::assertNull($draft->getWithholdingRateE4());
        // A recargo "yes" counts for a business customer only.
        $consumer = self::invoice();
        $consumer->changeCustomer(null, self::customer('ES', false, CustomerKind::Consumer), self::now());
        $consumer->changeTaxChoices(null, true, self::now());
        self::assertFalse($consumer->appliesRecargo());
        self::assertSame([], TaxOptions::of($consumer, $issuer, $catalogue)->surcharges);
        self::assertTrue($draft->appliesRecargo());
        // Without a customer no recargo applies, in the price and on the page alike.
        $nobody = new Invoice('0193a0b4-1111-7aaa-8bbb-123456789abd', 'default', 'invoice', 'default', 'F', 'EUR', 2, 'es', 'alice', self::now());
        $nobody->changeTaxChoices(null, true, self::now());
        self::assertFalse($nobody->appliesRecargo());
        self::assertSame([], TaxOptions::of($nobody, $issuer, $catalogue)->surcharges);
        // A full rectifying invoice keeps its lines' recargo rates; its catalogue is its original's issue date.
        $full = self::invoice(DocumentType::Rectifying);
        $full->markRectifying('x', 'F2026-1', new DateImmutable('2026-10-01'), RectificationKind::Full, RectificationCause::R1, TaxScenario::Domestic, self::now());
        self::assertTrue(TaxOptions::of($full, $issuer, $catalogue)->keepSurcharges);
        self::assertSame('2026-10-01', TaxOptions::catalogueDate($full, new DateImmutable('2026-12-24'))->value);
        self::assertSame('2026-12-24', TaxOptions::catalogueDate($draft, new DateImmutable('2026-12-24'))->value);
        self::assertFalse(TaxOptions::of($draft, $issuer, $catalogue)->keepSurcharges);
        [, $applied] = Pricing::price('ES', new PostalAddress('ES'), [new LineInput(10_000, -100, 210_000, surchargeRateE4: 52_000)], 'EUR', 2, null, new TaxOptions(TaxScenario::Domestic, false, null, [], true));
        self::assertSame(52_000, $applied[0]->surchargeRateE4);
    }

    public function testTaxOptions(): void
    {
        $catalogue = [new TaxRateOption(210_000, 'general', 52_000), new TaxRateOption(100_000, 'reduced', 14_000), new TaxRateOption(40_000, 'super'), new TaxRateOption(0, 'exempt', 5_000, TaxCategory::Exempt)];
        $issuer    = new IssuerProfile('S', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'L', null, '28013', 'Madrid'), defaultWithholding: new Percent(150_000));
        $draft     = self::invoice();
        $options   = TaxOptions::of($draft, $issuer, $catalogue);
        self::assertNull($options->scenario);
        self::assertFalse($options->reverseCharge);
        self::assertSame(150_000, $options->withholding?->e4);
        self::assertSame([], $options->surcharges);
        $draft->changeTaxChoices(70_000, true, self::now());
        $options = TaxOptions::of($draft, $issuer, $catalogue, null, true);
        self::assertSame(70_000, $options->withholding?->e4);
        self::assertTrue($options->reverseCharge);
        self::assertSame([210_000 => 52_000, 100_000 => 14_000], $options->surcharges);
        // No withholding for a consumer or a foreign customer; a rectifying draft forces its scenario.
        self::assertNull(TaxOptions::of($draft, $issuer, $catalogue, self::customer('ES', false, CustomerKind::Consumer))->withholding);
        self::assertNull(TaxOptions::of($draft, null, $catalogue)->withholding);
        $rectifying = self::invoice(DocumentType::Rectifying);
        $rectifying->markRectifying('x', 'F2026-1', new DateImmutable('2026-12-01'), RectificationKind::Differences, RectificationCause::R1, TaxScenario::Export, self::now());
        self::assertSame(TaxScenario::Export, TaxOptions::of($rectifying, $issuer, [])->scenario);
    }

    public function testViesCheck(): void
    {
        $now     = self::now();
        $checker = new class implements InvoiceViesCheckerInterface {
            /** @var list<string> */
            public array $seen = [];

            public bool $fail = false;

            public function check(string $country, string $vatNumber): ViesResult
            {
                $this->seen[] = $country . ':' . $vatNumber;
                if ($this->fail) {
                    throw new RuntimeException('VIES down');
                }

                return new ViesResult(ViesStatus::Valid, 'c', new DateTimeImmutable('2026-12-24'));
            }
        };
        $fr = new CustomerSnapshot('Acheteur', new PostalAddress('FR', 'L1', null, '75001', 'Paris'), new TaxId('FR40303265045', 'FR'));
        $gr = new CustomerSnapshot('Agorastis', new PostalAddress('GR', 'L1', null, '10431', 'Athens'), new TaxId('EL094259216', 'GR'));
        $de = new CustomerSnapshot('Käufer', new PostalAddress('DE', 'L1', null, '10115', 'Berlin'), new TaxId('136695976', 'DE'));
        self::assertSame(ViesStatus::Valid, ViesCheck::run($checker, 'ES', $fr, $now)?->status);
        ViesCheck::run($checker, 'ES', $gr, $now);
        ViesCheck::run($checker, 'ES', $de, $now);
        // Greece is `EL` in VIES.
        self::assertSame(['FR:40303265045', 'EL:094259216', 'DE:136695976'], $checker->seen);
        self::assertNull(ViesCheck::run($checker, 'ES', self::customer(), $now));
        self::assertNull(ViesCheck::run($checker, 'ES', null, $now));
        self::assertNull(ViesCheck::run($checker, 'ES', new CustomerSnapshot('Acheteur', new PostalAddress('FR', 'L1', null, '75001', 'Paris')), $now));
        self::assertSame(ViesStatus::Unavailable, ViesCheck::run(null, 'ES', $fr, $now)?->status);
        $checker->fail = true;
        $failed        = ViesCheck::run($checker, 'ES', $fr, $now);
        self::assertSame(ViesStatus::Unavailable, $failed->status);
        $answer = (new NullViesChecker(new MockClock('2026-12-24 10:00:00')))->check('FR', '40303265045');
        self::assertFalse($answer->isValid());
        self::assertNull($answer->consultationId);
    }
}
