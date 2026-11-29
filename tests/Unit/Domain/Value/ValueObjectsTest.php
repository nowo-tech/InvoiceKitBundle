<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Value;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxIdKind;
use Nowo\InvoiceKitBundle\Domain\Value\ActorProfile;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\CallOrigin;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerOption;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\Decimal;
use Nowo\InvoiceKitBundle\Domain\Value\DocumentHash;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceBrand;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceNumber;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceOutgoingMail;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSentMailRef;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\Quantity;
use Nowo\InvoiceKitBundle\Domain\Value\RecipientOption;
use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceLine;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TaxIdCheck;
use Nowo\InvoiceKitBundle\Domain\Value\TaxRateOption;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Domain\Value\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

use const PHP_INT_MAX;

final class ValueObjectsTest extends TestCase
{
    private const LOGO = 'data:image/png;base64,iVBORw0KGgo=';

    /**
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function invalid(): iterable
    {
        $es = static fn (): PostalAddress => new PostalAddress('ES');
        yield 'tenant empty' => [static fn (): TenantRef => new TenantRef('')];
        yield 'tenant edge space' => [static fn (): TenantRef => new TenantRef(' a')];
        yield 'actor control' => [static fn (): ActorRef => new ActorRef("a\nb")];
        yield 'invoice id' => [static fn (): InvoiceId => new InvoiceId('NOT-A-UUID')];
        yield 'currency' => [static fn (): Currency => Currency::of('XXX')];
        yield 'quantity zero' => [static fn (): Quantity => new Quantity(0)];
        yield 'quantity big' => [static fn (): Quantity => new Quantity(Quantity::MAX_E4 + 1)];
        yield 'percent' => [static fn (): Percent => new Percent(-1)];
        yield 'percent big' => [static fn (): Percent => new Percent(1_000_001)];
        yield 'decimal malformed' => [static fn (): int => Decimal::parse('1,5', 2)];
        yield 'decimal decimals' => [static fn (): int => Decimal::parse('1.123', 2)];
        yield 'decimal big' => [static fn (): int => Decimal::parse('999999999999999', 4)];
        yield 'tax id country' => [static fn (): TaxId => new TaxId('B1', 'es')];
        yield 'tax id key' => [static fn (): TaxId => new TaxId('---')];
        yield 'tax id long' => [static fn (): TaxId => new TaxId(str_repeat('A', 33))];
        yield 'address country' => [static fn (): PostalAddress => new PostalAddress('Spain')];
        yield 'address line' => [static fn (): PostalAddress => new PostalAddress('ES', str_repeat('a', 201))];
        yield 'iban' => [static fn (): Iban => new Iban('ES0000000000000000000000')];
        yield 'iban length' => [static fn (): Iban => new Iban('ES91210004184502000513')];
        yield 'iban format' => [static fn (): Iban => new Iban('1234')];
        yield 'issuer email' => [static fn (): IssuerProfile => new IssuerProfile(null, null, null, email: 'nope')];
        yield 'issuer bic' => [static fn (): IssuerProfile => new IssuerProfile(null, null, null, bic: 'xx')];
        yield 'issuer terms' => [static fn (): IssuerProfile => new IssuerProfile(null, null, null, paymentTermsDays: 400)];
        yield 'issuer logo' => [static fn (): IssuerProfile => new IssuerProfile(null, null, null, logoDataUri: 'data:image/svg+xml;base64,AA==')];
        yield 'issuer notes' => [static fn (): IssuerProfile => new IssuerProfile(null, null, null, defaultNotes: "\x01")];
        yield 'customer email' => [static fn (): CustomerSnapshot => new CustomerSnapshot('A', $es(), email: 'x')];
        yield 'customer locale' => [static fn (): CustomerSnapshot => new CustomerSnapshot('A', $es(), locale: 'xx')];
        yield 'customer name' => [static fn (): CustomerSnapshot => new CustomerSnapshot(' ', $es())];
        yield 'customer ref type' => [static fn (): CustomerRef => new CustomerRef('Crm', '1')];
        yield 'source ref no colon' => [static fn (): SourceRef => SourceRef::parse('nocolon')];
        yield 'source ref id' => [static fn (): SourceRef => SourceRef::parse('crm.quote:')];
        yield 'number' => [static fn (): InvoiceNumber => new InvoiceNumber('F 1', 'default', 'F#', 1)];
        yield 'number sequence' => [static fn (): InvoiceNumber => new InvoiceNumber('F1', 'default', 'F#', 0)];
        yield 'number period' => [static fn (): InvoiceNumber => new InvoiceNumber('F1', 'default', 'F #', 1)];
        yield 'rate zero' => [static fn (): ExchangeRate => new ExchangeRate(Currency::of('USD'), 0, new DateImmutable('2026-01-01'))];
        yield 'rate eur' => [static fn (): ExchangeRate => new ExchangeRate(Currency::of('EUR'), 1, new DateImmutable('2026-01-01'))];
        yield 'rate source' => [static fn (): ExchangeRate => new ExchangeRate(Currency::of('USD'), 1, new DateImmutable('2026-01-01'), 'web')];
        yield 'hash' => [static fn (): DocumentHash => new DocumentHash('ABC')];
        yield 'pdf' => [static fn (): RenderedPdf => new RenderedPdf('hello')];
        yield 'brand logo' => [static fn (): InvoiceBrand => new InvoiceBrand('B', 'http://x')];
        yield 'brand colour' => [static fn (): InvoiceBrand => new InvoiceBrand('B', null, 'red')];
        yield 'audit action' => [static fn (): AuditEntry => new AuditEntry(TenantRef::default(), null, 'other.x', new DateTimeImmutable())];
        yield 'recipient' => [static fn (): RecipientOption => new RecipientOption('x')];
        yield 'source line discounts' => [static fn (): SourceLine => new SourceLine('L', 10_000, 1, 0, discountPercentE4: 1, discountMinor: 1)];
        yield 'source line percent' => [static fn (): SourceLine => new SourceLine('L', 10_000, 1, 0, discountPercentE4: -5)];
        yield 'source document lines' => [static fn (): SourceDocument => new SourceDocument(new SourceRef('crm.quote', '1'), Currency::of('EUR'), 'Q', [], 0)];
        yield 'secret purpose' => [static fn (): SecretContext => new SecretContext(TenantRef::default(), 'Bad')];
        yield 'mail recipients' => [static fn (): InvoiceOutgoingMail => self::mail([])];
        yield 'mail recipient' => [static fn (): InvoiceOutgoingMail => self::mail(['bad'])];
        yield 'mail reply' => [static fn (): InvoiceOutgoingMail => self::mail(['a@b.co'], 'bad')];
        yield 'money currencies' => [static fn (): Money => (new Money(1, Currency::of('EUR')))->plus(new Money(1, Currency::of('USD')))];
        yield 'text line' => [static fn (): string => Text::line('', 5, 'X')];
        yield 'text optional' => [static fn (): ?string => Text::optionalText("\x07", 5, 'X')];
        yield 'date' => [static fn (): DateImmutable => new DateImmutable('2026-02-30')];
        yield 'date format' => [static fn (): DateImmutable => new DateImmutable('2026-2-3')];
    }

    #[DataProvider('invalid')]
    public function testInvalidInputIsRefused(Closure $make): void
    {
        $this->expectException(InvalidArgumentException::class);
        $make();
    }

    /**
     * @param list<string> $to
     */
    private static function mail(array $to, ?string $reply = null): InvoiceOutgoingMail
    {
        return new InvoiceOutgoingMail(TenantRef::default(), 'id', 'F1', $to, 'S', 'B', 'en', 'F1.pdf', '%PDF-', $reply);
    }

    public function testValidValues(): void
    {
        self::assertSame('default', TenantRef::default()->value);
        self::assertTrue(TenantRef::default()->equals(new TenantRef('default')));
        self::assertSame('a', (new ActorRef('a'))->value);
        self::assertSame('0193a0b4-1111-7aaa-8bbb-123456789abc', (new InvoiceId('0193a0b4-1111-7aaa-8bbb-123456789abc'))->value);
        self::assertSame(0, Currency::of('JPY')->exponent);
        self::assertSame(3, Currency::of('KWD')->exponent);
        self::assertSame(2, Currency::of('EUR')->exponent);
        self::assertTrue(Currency::isKnown('USD'));
        self::assertFalse(Currency::isKnown('ZZZ'));
        self::assertContains('JPY', Currency::codes());
        self::assertTrue(Currency::of('EUR')->equals(Currency::of('EUR')));

        $eur = Currency::of('EUR');
        self::assertSame(3, (new Money(1, $eur))->plus(new Money(2, $eur))->minor);
        self::assertSame('-0.05', (new Money(-5, $eur))->decimal());
        self::assertSame('12', Money::format(12, 0));
        self::assertSame('1.234', Money::format(1234, 3));

        self::assertSame(15000, Decimal::parse('1.5', 4));
        self::assertSame(-15000, Decimal::parse('-1.5', 4));
        self::assertSame(0, Decimal::parse('0', 2));
        self::assertSame('1.5', Decimal::format(15000, 4));
        self::assertSame('-2', Decimal::format(-20000, 4));
        self::assertSame('-922337203685477.5807', Decimal::format(-PHP_INT_MAX - 1, 4));

        self::assertSame('1.5', Quantity::fromDecimal('1.5')->decimal());
        self::assertSame('21', Percent::fromDecimal('21')->decimal());

        $tax = new TaxId('b-12.345 674', 'ES', TaxIdKind::EsCif);
        self::assertSame('B12345674', $tax->key);
        self::assertSame('ABC', TaxId::keyOf('a/b.c'));

        $address = new PostalAddress('ES', 'Calle', null, '28001', 'Madrid', 'Madrid');
        self::assertTrue($address->isComplete());
        self::assertFalse((new PostalAddress('ES'))->isComplete());

        $iban = new Iban('es91 2100 0418 4502 0005 1332');
        self::assertSame('ES9121000418450200051332', $iban->value);
        self::assertSame('1332', $iban->last4());
        self::assertSame('ES** **** **** **** **05 1332', $iban->masked());
        self::assertSame('ES91 2100 0418 4502 0005 1332', $iban->formatted());
        self::assertTrue(Iban::isValid('GB82WEST12345698765432'));
        self::assertTrue(Iban::isValid('BR1800360305000010009795493C1'));

        $issuer = new IssuerProfile('Seller', $tax, $address, 'Trade', 'a@b.co', '600', $iban, 'BBVAESMMXXX', 'Holder', 15, 'Notes', 'Footer', new Percent(150_000), self::LOGO);
        self::assertSame([], $issuer->missingFields());
        self::assertSame('ES', $issuer->country());
        $empty = new IssuerProfile(null, null, null);
        self::assertSame(IssuerProfile::REQUIRED, $empty->missingFields());
        self::assertNull($empty->country());
        self::assertSame(['address_line1', 'postal_code', 'city'], (new IssuerProfile('S', $tax, new PostalAddress('ES')))->missingFields());

        $customer = new CustomerSnapshot('Buyer', $address, $tax, 'x@y.co', CustomerKind::Consumer, true, true, 'es');
        self::assertTrue($customer->naturalPerson);

        $ref = CustomerRef::parse('crm.company:42');
        self::assertSame('crm.company:42', $ref->toString());
        self::assertSame('crm.quote:a:b', SourceRef::parse('crm.quote:a:b')->toString());

        $number = new InvoiceNumber('F2026-1', 'default', 'F2026-#', 1);
        self::assertTrue(InvoiceNumber::isValid('F2026-1'));
        self::assertSame(1, $number->sequence);

        $rate = ExchangeRate::fromDecimal(Currency::of('USD'), '1.0842', new DateImmutable('2026-01-01'), 'ecb');
        self::assertSame(1_084_200, $rate->perEurE6);
        self::assertSame('1.0842', $rate->decimal());

        $hash = DocumentHash::of('x');
        self::assertTrue($hash->matches('x'));
        self::assertFalse($hash->matches('y'));
        $pdf = new RenderedPdf('%PDF-1.4 x');
        self::assertSame(10, $pdf->size());
        self::assertTrue($pdf->hash->matches('%PDF-1.4 x'));

        self::assertSame('Invoice', InvoiceBrand::neutral()->name);
        self::assertSame(self::LOGO, (new InvoiceBrand('B', self::LOGO))->logoDataUri);

        $entry = new AuditEntry(TenantRef::default(), new ActorRef('a'), 'invoice.issued', new DateTimeImmutable(), 'id', 'F1', ['n' => 1], 'api');
        self::assertSame('api', $entry->channel);
        self::assertSame('Ana', (new ActorProfile('a', 'Ana'))->name);
        self::assertSame('Buyer', (new CustomerOption($ref, 'Buyer', 'hint'))->label);
        self::assertSame('a@b.co', (new RecipientOption('a@b.co', 'A'))->email);
        $line = new SourceLine('L', 10_000, 100, 210_000, discountPercentE4: 50_000, productRef: 'p', sku: 's', sourceLineRef: 'r');
        self::assertSame(50_000, $line->discountPercentE4);
        $doc = new SourceDocument(new SourceRef('crm.quote', '1'), Currency::of('EUR'), 'Q', [$line], 100, $ref, 'https://x');
        self::assertSame(100, $doc->totalMinor);
        self::assertSame(210_000, (new TaxRateOption(210_000, 'rate.general'))->rateE4);
        self::assertTrue((new TaxIdCheck(true, $tax))->valid);
        self::assertSame('m1', (new InvoiceSentMailRef('m1'))->reference);
        self::assertSame('7:default|issuer.iban', (new SecretContext(TenantRef::default(), 'issuer.iban'))->associatedData());
        self::assertSame('web', (new CallOrigin())->channel);
        self::assertSame('F1', self::mail(['a@b.co'], 'r@b.co')->number);

        self::assertTrue(Text::isLine('ok', 5));
        self::assertFalse(Text::isLine("a\u{2028}b", 5));
        self::assertSame('ok', Text::optionalLine('ok', 5, 'X'));
        self::assertNull(Text::optionalLine(null, 5, 'X'));
        self::assertSame("a\nb", Text::optionalText("a\nb", 5, 'X'));
        self::assertTrue(Text::isCountry('ES'));
        self::assertTrue(Text::isEmail('a@b.co'));
        self::assertFalse(Text::isEmail('a@b'));

        $date = new DateImmutable('2026-01-31');
        self::assertSame('2026-02-01', $date->plusDays(1)->value);
        self::assertSame('2026-01-30', $date->plusDays(-1)->value);
        self::assertSame(-1, $date->compare(new DateImmutable('2026-02-01')));
        self::assertSame('2026-01-01', DateImmutable::of(new DateTimeImmutable('2025-12-31 23:30:00', new DateTimeZone('UTC')), 'Europe/Madrid')->value);
        self::assertSame('2025-12-31', DateImmutable::of(new DateTimeImmutable('2025-12-31 23:30:00', new DateTimeZone('UTC')))->value);
        self::assertSame('2026-01-31 00:00:00', $date->toDateTime()->format('Y-m-d H:i:s'));
    }
}
