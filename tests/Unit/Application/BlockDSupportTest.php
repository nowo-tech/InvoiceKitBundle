<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\InvoiceKitBundle\Application\Access\SystemCaller;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceTextsInterface;
use Nowo\InvoiceKitBundle\Application\Support\MailTokens;
use Nowo\InvoiceKitBundle\Application\Support\PayLinks;
use Nowo\InvoiceKitBundle\Application\Support\PaymentRules;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Port\InvoicePaymentLinkProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Tax\InvoiceTotalsCalculator;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceNumber;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

use function is_string;
use function mt_rand;
use function mt_srand;
use function preg_match;
use function sprintf;
use function str_repeat;
use function strlen;

/**
 * Block D support: the reference and key rules (no card number is ever stored), the request hash, the Pay link filter
 * and provider guard, the e-mail tokens with the Pay line, and the system caller of the scheduler and the webhook.
 */
final class BlockDSupportTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function references(): iterable
    {
        yield 'transfer' => ['TRF 2026-12-24 / 0042', true];
        yield 'visa plain' => ['card 4111111111111111', false];
        yield 'visa spaced' => ['4111 1111 1111 1111', false];
        yield 'visa dashed' => ['paid 4111-1111-1111-1111 ok', false];
        yield 'amex' => ['378282246310005', false];
        yield 'not luhn' => ['4111111111111112', true];
        yield 'iban digits' => ['ES9121000418450200051332', true];
        yield 'long run without a card' => ['9999999999999999999999', true];
        yield 'dots' => ['4111.1111.1111.1111', false];
        yield 'slashes' => ['4111/1111/1111/1111', false];
        yield 'double spaces' => ['4111  1111 1111 1111', false];
        yield 'no-break space' => ["4111\u{00A0}1111\u{00A0}1111\u{00A0}1111", false];
        yield 'underscores' => ['4111_1111_1111_1111', false];
        yield 'glued to a digit before (not detected)' => ['04111111111111111', true];
        yield 'glued to digits after (not detected)' => ['41111111111111111234', true];
        yield 'mastercard 2-series' => ['2223 0031 2200 3222', false];
        yield 'iban spaced' => ['ES91 2100 0418 4502 0005 1332 ok', true];
        yield 'iban then a comma' => ['ES9121000418450200051332, paid', true];
        yield 'iban broken by dashes' => ['ES91-2100-0418-4502-0005-1332', true];
        yield 'card after a word ending in letters and digits' => ['ref12: 4111 1111 1111 1111', false];
        yield 'unlisted country code' => ['XX12, 4111 1111 1111 1111', false];
        yield 'card dressed as an iban (not detected)' => ['DE95 4111 1111 1111 1111 00', true];
        yield 'twenty digits' => ['20261224000000004242', true];
        yield 'two ten-digit groups' => ['4111111111 1111111111', true];
        yield 'invoice and order' => ['F2026/123456 12345678', true];
        yield 'two iso dates' => ['2026-05-12 2026-06-03', true];
        yield 'redsys order and authorisation' => ['redsys:000123456789 411111', true];
        yield 'iban lower case' => ['es9121000418450200051332', true];
        yield 'not an iban' => ['ES0021000418450200051332', true];
        yield 'invoice and date' => ['INV F2026-00012 20261224', true];
        yield 'short' => ['411111111111', true];
        yield 'two lines' => ["a\nb", false];
        yield 'too long' => [str_repeat('a', 141), false];
        yield 'blank' => ['  ', false];
    }

    #[DataProvider('references')]
    public function testReference(string $reference, bool $ok): void
    {
        self::assertSame($ok, PaymentRules::isReference($reference));
    }

    public function testOrdinaryReferencesAreNotRefused(): void
    {
        // ZPR-v-1: the shapes of SEPA, bank and invoice references (random digits) are never taken for a card.
        mt_srand(20261224);
        $digits = static function (int $n): string {
            $out = '';
            for ($i = 0; $i < $n; ++$i) {
                $out .= (string) mt_rand(0, 9);
            }

            return $out;
        };
        $refused = 0;
        for ($i = 0; $i < 2_000; ++$i) {
            foreach ([$digits(20), $digits(10) . ' ' . $digits(10), 'F2026/' . $digits(6) . ' ' . $digits(8), sprintf('2026-%02d-%02d 2026-%02d-%02d', mt_rand(1, 12), mt_rand(1, 28), mt_rand(1, 12), mt_rand(1, 28))] as $reference) {
                $refused += PaymentRules::hasCardNumber($reference) ? 1 : 0;
            }
        }
        self::assertSame(0, $refused);
    }

    public function testKeysHashesAndLinks(): void
    {
        self::assertSame(1, preg_match(PaymentRules::KEY, 'evt_1Nq.x:y-z'));
        self::assertSame(0, preg_match(PaymentRules::KEY, 'with space'));
        self::assertSame(0, preg_match(PaymentRules::KEY, str_repeat('k', 129)));
        self::assertSame(1, preg_match(PaymentRules::GATEWAY, 'stripe'));
        self::assertSame(0, preg_match(PaymentRules::GATEWAY, 'Stripe'));
        self::assertSame(64, strlen(PaymentRules::requestHash(['a', 'b'])));
        self::assertNotSame(PaymentRules::requestHash(['a', 'b']), PaymentRules::requestHash(['ab', '']));
        self::assertTrue(PaymentRules::isPayLink('https://pay.example.com/i/abc?x=1'));
        self::assertFalse(PaymentRules::isPayLink('http://pay.example.com/'));
        self::assertFalse(PaymentRules::isPayLink('https://'));
        self::assertFalse(PaymentRules::isPayLink('https://pay.example.com/a b'));
        self::assertFalse(PaymentRules::isPayLink('https://pay.example.com/"><script>'));
        self::assertFalse(PaymentRules::isPayLink('javascript:alert(1)'));
        self::assertFalse(PaymentRules::isPayLink('https://x.example/' . str_repeat('a', 2048)));
    }

    public function testPayLinks(): void
    {
        $tenant  = TenantRef::default();
        $invoice = self::issued();
        self::assertFalse((new PayLinks())->enabled());
        self::assertNull((new PayLinks())->of($tenant, $invoice));
        $seen     = [];
        $provider = new class($seen) implements InvoicePaymentLinkProviderInterface {
            /** @param list<string> $seen */
            public function __construct(public array $seen, public ?string $answer = 'https://pay.example.com/x', public bool $fail = false)
            {
            }

            public function linkFor(TenantRef $tenant, InvoiceId $invoice, Money $outstanding): ?string
            {
                $this->seen[] = $invoice->value . ' ' . $outstanding->minor . ' ' . $outstanding->currency->code;

                return $this->fail ? throw new RuntimeException('down') : $this->answer;
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $exception     = $context['exception'] ?? null;
                $this->lines[] = (is_string($level) ? $level : '') . ' ' . $message . ' ' . (is_string($exception) ? $exception : '');
            }
        };
        $links = new PayLinks($provider, $logger);
        self::assertTrue($links->enabled());
        self::assertSame('https://pay.example.com/x', $links->of($tenant, $invoice));
        self::assertSame([$invoice->getId() . ' 12100 EUR'], $provider->seen);
        $provider->answer = 'http://insecure.example.com/';
        self::assertNull($links->of($tenant, $invoice));
        $provider->answer = null;
        self::assertNull($links->of($tenant, $invoice));
        $provider->fail = true;
        self::assertNull($links->of($tenant, $invoice));
        self::assertSame(['warning nowo_invoice_kit: the payment link provider failed; no Pay link is shown. ' . RuntimeException::class], $logger->lines);
        // Nothing outstanding: the provider is not asked.
        $invoice->recordPayment(12_100, self::now());
        $provider->fail = false;
        self::assertNull($links->of($tenant, $invoice));
        self::assertCount(4, $provider->seen);
    }

    public function testMailTokens(): void
    {
        $invoice = self::issued();
        $texts   = new class implements InvoiceTextsInterface {
            public function translate(string $key, array $parameters, string $locale): string
            {
                return $key . '|' . ($parameters['%link%'] ?? '') . '|' . $locale;
            }
        };
        $tokens = MailTokens::of($invoice, 'https://pay.example.com/x');
        self::assertSame('121.00 EUR', $tokens['{outstanding}']);
        self::assertSame('https://pay.example.com/x', $tokens['{pay_link}']);
        self::assertSame('F2026-1 S', MailTokens::subject("{number}\r\n{issuer}", $tokens));
        self::assertSame("Pay {outstanding_x}\n\nmail.pay_link|https://pay.example.com/x|es", MailTokens::body('Pay {outstanding_x}', $tokens, $texts, 'es'));
        self::assertSame('Pay https://pay.example.com/x', MailTokens::body('Pay {pay_link}', $tokens, $texts, 'es'));
        $none = MailTokens::of($invoice, null);
        self::assertSame('Pay ', MailTokens::body('Pay {pay_link}', $none, $texts, 'es'));
        self::assertSame('Hi', MailTokens::body('Hi', $none, $texts, 'es'));
    }

    public function testSystemCaller(): void
    {
        $caller = new SystemCaller(TenantRef::default(), new ActorRef('system'), 'scheduler');
        self::assertSame('default', $caller->tenant()->value);
        self::assertSame('system', $caller->actor()->value);
        self::assertTrue($caller->isGranted(InvoicePermission::Manage, TenantRef::default(), new ActorRef('x')));
        self::assertSame('scheduler', $caller->origin()->channel);
        $caller->beginUnit();
        $caller->endUnit(null);
        self::assertSame('system', (new SystemCaller(TenantRef::default(), new ActorRef('s')))->origin()->channel);
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-24 10:00:00', new DateTimeZone('UTC'));
    }

    private static function issued(): Invoice
    {
        $invoice = new Invoice('0193a0b4-1111-7aaa-8bbb-123456789abc', 'default', 'invoice', 'default', 'F', 'EUR', 2, 'es', 'alice', self::now());
        $invoice->changeCustomer(null, new CustomerSnapshot('Buyer', new PostalAddress('ES', 'L1', null, '28001', 'City'), new TaxId('B58818501', 'ES')), self::now());
        $invoice->issue(new InvoiceNumber('F2026-1', 'default', 'F2026-#', 1), new InvoiceSeries($invoice->getDocumentType(), 'default', 'F', 'F{YYYY}-{NUM}'), new DateImmutable('2026-12-24'), 'alice', ['legal_name' => 'S'], null, null, TaxScenario::Domestic, InvoiceTotalsCalculator::compute([new LineInput(10_000, 10_000, 210_000)]), self::now());

        return $invoice;
    }
}
