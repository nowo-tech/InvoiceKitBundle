<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Model;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Model\IdempotencyRecord;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceDelivery;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceLine;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceSettings;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceTaxGroup;
use Nowo\InvoiceKitBundle\Domain\Model\IssuerRecord;
use Nowo\InvoiceKitBundle\Domain\Model\Sequence;
use Nowo\InvoiceKitBundle\Domain\Model\StoredDocument;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxGroupTotal;
use PHPUnit\Framework\TestCase;

use function fopen;
use function fwrite;

final class RecordsTest extends TestCase
{
    public function testLine(): void
    {
        $line = new InvoiceLine('l1', 't', 'i', 2, 'Desc', '15000', '999', '1499', TaxCategory::Exempt, 0, SupplyKind::Goods, null, '100', ExemptionCode::E1, 'Reason', 5000, true, 'p1', 'sku', 'src');
        self::assertSame(['l1', 't', 'i', 2, 'Desc', 15000, 999, 1499], [$line->getId(), $line->getTenantId(), $line->getInvoiceId(), $line->getPosition(), $line->getDescription(), $line->getQuantityE4(), $line->getUnitPriceMinor(), $line->getBaseMinor()]);
        self::assertSame(TaxCategory::Exempt, $line->getTaxCategory());
        self::assertSame(0, $line->getTaxRateE4());
        self::assertSame(SupplyKind::Goods, $line->getSupplyKind());
        self::assertNull($line->getDiscountPercentE4());
        self::assertSame(100, $line->getDiscountMinor());
        self::assertSame(ExemptionCode::E1, $line->getExemptionCode());
        self::assertSame('Reason', $line->getExemptionReason());
        self::assertSame(5000, $line->getSurchargeRateE4());
        self::assertTrue($line->isSubjectToWithholding());
        self::assertSame('p1', $line->getProductRef());
        self::assertSame('sku', $line->getSku());
        self::assertSame('src', $line->getSourceLineRef());
        $input = $line->toInput();
        self::assertSame(100, $input->discountMinor);
        self::assertNull((new InvoiceLine('l', 't', 'i', 0, 'D', 1, 1, 1, TaxCategory::Standard, 0))->getDiscountMinor());
    }

    public function testTaxGroup(): void
    {
        $group = new InvoiceTaxGroup('i', 't', 'k', new TaxGroupTotal('k', TaxCategory::Exempt, 0, 0, ExemptionCode::E2, 100, 0, 0, 50, 0, 0));
        self::assertSame('i', $group->getInvoiceId());
        self::assertSame('t', $group->getTenantId());
        self::assertSame('E2', $group->getQualification());
        $total = $group->toTotal();
        self::assertSame(ExemptionCode::E2, $total->exemptionCode);
        self::assertSame(50, $total->baseEurMinor);
        $plain = (new InvoiceTaxGroup('i', 't', 'k', new TaxGroupTotal('k', TaxCategory::Standard, 210_000, 0, null, 100, 21, 0)))->toTotal();
        self::assertNull($plain->exemptionCode);
        self::assertNull($plain->taxEurMinor);
    }

    public function testSequenceSettingsIssuer(): void
    {
        $now      = new DateTimeImmutable();
        $sequence = new Sequence('t', 'invoice', 'default', 'F#', '7', $now);
        self::assertSame(['t', 'invoice', 'default', 'F#', 7], [$sequence->getTenantId(), $sequence->getDocumentType(), $sequence->getSeriesKey(), $sequence->getPeriodKey(), $sequence->getNextValue()]);
        self::assertSame($now, $sequence->getLastIssueDate());

        $settings = new InvoiceSettings('t', 6, 'S', 'B', $now);
        $settings->change(7, null, null, $now);
        self::assertSame(['t', 7, null, null, 2], [$settings->getTenantId(), $settings->getRetentionYears(), $settings->getMailSubject(), $settings->getMailBody(), $settings->getVersion()]);
        self::assertSame($now, $settings->getUpdatedAt());

        $issuer = new IssuerRecord('t', ['legal_name' => 'S'], 'sealed', '1332', 30, null, $now, 'a');
        $issuer->change(['legal_name' => 'T'], null, null, 15, 150_000, $now, 'b');
        self::assertSame(['t', ['legal_name' => 'T'], null, null, 15, 150_000, 2, 'b'], [$issuer->getTenantId(), $issuer->getFields(), $issuer->getIbanSealed(), $issuer->getIbanLast4(), $issuer->getPaymentTermsDays(), $issuer->getDefaultWithholdingE4(), $issuer->getVersion(), $issuer->getUpdatedBy()]);
        self::assertSame($now, $issuer->getUpdatedAt());
    }

    public function testDeliveryAndDocuments(): void
    {
        $now      = new DateTimeImmutable();
        $delivery = new InvoiceDelivery('d', 't', 'i', 'send', ['A@x.co', 'b@x.co'], $now, 'alice', 'm1');
        self::assertSame('["a@x.co","b@x.co"]', $delivery->getRecipientsKey());
        self::assertFalse($delivery->redactRecipients(['c@x.co'], '[r]', $now));
        self::assertNull($delivery->getRedactedAt());
        self::assertTrue($delivery->redactRecipients(['a@x.co'], '[r]', $now));
        self::assertSame(['[r]', 'b@x.co'], $delivery->getRecipients());
        self::assertSame('["[r]","b@x.co"]', $delivery->getRecipientsKey());
        self::assertSame($now, $delivery->getRedactedAt());
        $delivery->replaceActor('p');
        self::assertSame(['d', 't', 'i', 'send', 'p', 'm1'], [$delivery->getId(), $delivery->getTenantId(), $delivery->getInvoiceId(), $delivery->getKind(), $delivery->getActorId(), $delivery->getMailRef()]);
        self::assertEquals($now, $delivery->getSentAt());

        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, '%PDF-x');
        $document = new StoredDocument('i', 't', 'h', $stream, 6, 'es', $now);
        self::assertSame('%PDF-x', $document->getContent());
        self::assertSame('%PDF-x', $document->getContent());
        self::assertSame(['i', 't', 'h', 6, 'es'], [$document->getInvoiceId(), $document->getTenantId(), $document->getSha256(), $document->getByteSize(), $document->getLocale()]);
        self::assertEquals($now, $document->getCreatedAt());
        self::assertSame('%PDF-y', (new StoredDocument('i', 't', 'h', '%PDF-y', 6, 'es', $now))->getContent());
        /* @phpstan-ignore argument.type */
        self::assertSame('', (new StoredDocument('i', 't', 'h', 42, 6, 'es', $now))->getContent());

        $record = new IdempotencyRecord('t', 'k', 'op', 'hash', ['a' => 1], $now);
        self::assertSame(['t', 'k', 'op', 'hash', ['a' => 1]], [$record->getTenantId(), $record->getIdemKey(), $record->getOperation(), $record->getRequestHash(), $record->getResponse()]);
        self::assertEquals($now, $record->getCreatedAt());
    }
}
