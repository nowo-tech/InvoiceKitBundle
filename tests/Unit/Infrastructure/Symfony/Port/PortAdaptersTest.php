<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Infrastructure\Symfony\Port;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Model\IssuerRecord;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceOutgoingMail;
use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Infrastructure\Crypto\SodiumSecretBox;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\ConfiguredFeatureGate;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\ConfiguredSeriesProvider;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\KitIssuerProvider;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\LoggerAuditSink;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\NeutralBrandProvider;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\NullActorDirectory;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\RoleAccessChecker;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\SecurityActorResolver;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\SingleTenantResolver;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\SymfonyMailerSender;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\SymfonyRateLimiter;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\TranslatorTexts;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\UuidV7Generator;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Translation\Translator;

use function date_default_timezone_get;

final class PortAdaptersTest extends TestCase
{
    public function testSimpleDefaults(): void
    {
        $tenant = TenantRef::default();
        self::assertSame('default', (new SingleTenantResolver())->current()->value);
        self::assertSame(date_default_timezone_get(), (new SingleTenantResolver())->timeZoneOf($tenant));
        self::assertFalse((new ConfiguredFeatureGate())->isEnabled($tenant));
        self::assertTrue((new ConfiguredFeatureGate(true))->isEnabled($tenant));
        self::assertSame('Invoice', (new NeutralBrandProvider())->brandOf($tenant)->name);
        self::assertSame([], (new NullActorDirectory())->profiles($tenant, ['a']));
        self::assertMatchesRegularExpression('/\A[0-9a-f-]{36}\z/', (new UuidV7Generator())->next());
        $series = new ConfiguredSeriesProvider(['invoice' => 'F{YYYY}-{NUM}']);
        self::assertSame('default', $series->defaultSeriesKey($tenant, DocumentType::Invoice));
        self::assertCount(1, $series->seriesFor($tenant, DocumentType::Invoice));
        self::assertSame([], $series->seriesFor($tenant, DocumentType::Proforma));
        self::assertSame('Invoice', $series->seriesFor($tenant, DocumentType::Invoice)[0]->label);
        self::assertSame('Facturas', (new ConfiguredSeriesProvider(['invoice' => 'F{NUM}'], ['invoice' => 'Facturas']))->seriesFor($tenant, DocumentType::Invoice)[0]->label);
        $translator = new Translator('en');
        self::assertSame('mail.subject', (new TranslatorTexts($translator))->translate('mail.subject', [], 'en'));
    }

    public function testRoleAccessChecker(): void
    {
        $tenant = TenantRef::default();
        $actor  = new ActorRef('a');
        $roles  = ['view' => ['ROLE_A', 'ROLE_B'], 'issue' => ['ROLE_X']];
        $auth   = new class implements AuthorizationCheckerInterface {
            public function isGranted(mixed $attribute, mixed $subject = null, mixed $accessDecision = null): bool
            {
                if ($attribute === 'ROLE_X') {
                    throw new RuntimeException('no token');
                }

                return $attribute === 'ROLE_B';
            }
        };
        $checker = new RoleAccessChecker($roles, $auth);
        self::assertTrue($checker->isGranted(InvoicePermission::View, $tenant, $actor));
        self::assertFalse($checker->isGranted(InvoicePermission::Issue, $tenant, $actor));
        self::assertFalse($checker->isGranted(InvoicePermission::Manage, $tenant, $actor));
        self::assertFalse((new RoleAccessChecker($roles))->isGranted(InvoicePermission::View, $tenant, $actor));
        self::assertTrue((new RoleAccessChecker([], null, true))->isGranted(InvoicePermission::Manage, $tenant, $actor));
    }

    public function testActorResolver(): void
    {
        $tokens = new TokenStorage();
        self::assertNull((new SecurityActorResolver($tokens))->current());
        self::assertSame('anonymous', (new SecurityActorResolver($tokens, true))->current()?->value);
        self::assertNull((new SecurityActorResolver())->current());
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('alice', null), 'main'));
        self::assertSame('alice', (new SecurityActorResolver($tokens))->current()?->value);
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser(' bad', null), 'main'));
        self::assertNull((new SecurityActorResolver($tokens))->current());
    }

    public function testAuditSink(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, array<mixed>}> */
            public array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = [(string) $message, $context];
            }
        };
        (new LoggerAuditSink($logger))->record(new AuditEntry(TenantRef::default(), new ActorRef('a'), 'invoice.issued', new DateTimeImmutable(), 'i', 'F1', ['n' => 1]));
        (new LoggerAuditSink())->record(new AuditEntry(TenantRef::default(), null, 'invoice.issued', new DateTimeImmutable()));
        // Audit ZFG-I3: a missing `logger` service passes null (`nullOnInvalid()`).
        (new LoggerAuditSink())->record(new AuditEntry(TenantRef::default(), null, 'invoice.issued', new DateTimeImmutable()));
        self::assertCount(1, $logger->lines);
        self::assertSame('invoice.issued', $logger->lines[0][1]['action']);
    }

    public function testMailer(): void
    {
        $mailer = new class implements MailerInterface {
            /** @var list<RawMessage> */
            public array $sent = [];

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->sent[] = $message;
            }
        };
        $sender = new SymfonyMailerSender($mailer, 'billing@example.com');
        $sender->send(new InvoiceOutgoingMail(TenantRef::default(), 'i', 'F1', ['a@b.co'], 'Subject', 'Body', 'en', 'F1.pdf', '%PDF-', 'reply@b.co', 'Seller'));
        $sender->send(new InvoiceOutgoingMail(TenantRef::default(), 'i', 'F1', ['a@b.co'], 'Subject', 'Body', 'en', 'F1.pdf', '%PDF-'));
        self::assertCount(2, $mailer->sent);
        $first = $mailer->sent[0];
        self::assertInstanceOf(Email::class, $first);
        self::assertSame('reply@b.co', $first->getReplyTo()[0]->getAddress());
        self::assertCount(1, $first->getAttachments());
    }

    public function testRateLimiter(): void
    {
        $factory = new RateLimiterFactory(['id' => 't', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage());
        $limiter = new SymfonyRateLimiter(['send' => $factory]);
        $limiter->consume('pdf', 'k');
        $limiter->consume('send', 'k');
        try {
            $limiter->consume('send', 'k');
            self::fail('Expected a refusal.');
        } catch (RateLimitedException $e) {
            self::assertSame('send', $e->bucket);
            self::assertGreaterThanOrEqual(1, $e->retryAfter);
        }
    }

    public function testKitIssuerProvider(): void
    {
        $tenant = TenantRef::default();
        $box    = new SodiumSecretBox(['k1' => 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=']);
        $sealed = $box->seal('ES9121000418450200051332', new SecretContext($tenant, KitIssuerProvider::IBAN_PURPOSE));
        $rows   = [
            new IssuerRecord('default', ['legal_name' => 'S', 'tax_id' => 'A58818501', 'country' => 'ES', 'address_line1' => 'L', 'postal_code' => '1', 'city' => 'C'], $sealed, '1332', 15, 150_000, new DateTimeImmutable(), null),
            new IssuerRecord('default', ['legal_name' => 'S'], 'broken', null, 30, null, new DateTimeImmutable(), null),
            new IssuerRecord('default', [], null, null, 30, null, new DateTimeImmutable(), null),
            null,
        ];
        $store = $this->createMock(InvoiceStoreInterface::class);
        $store->method('issuer')->willReturnOnConsecutiveCalls(...$rows);
        $logger = new class extends AbstractLogger {
            public int $count = 0;

            public function log($level, string|Stringable $message, array $context = []): void
            {
                ++$this->count;
            }
        };
        $provider = new KitIssuerProvider($store, $box, $logger);
        $first    = $provider->issuerOf($tenant);
        self::assertSame('ES9121000418450200051332', $first?->iban?->value);
        self::assertSame(15, $first->paymentTermsDays);
        self::assertSame(150_000, $first->defaultWithholding?->e4);
        self::assertNull($provider->issuerOf($tenant)?->iban);
        self::assertSame(1, $logger->count);
        self::assertNull($provider->issuerOf($tenant)?->legalName);
        self::assertNull($provider->issuerOf($tenant));
    }

    public function testKitIssuerProviderWithoutALogger(): void
    {
        // Audit ZFG-I3: a missing `logger` service passes null (`nullOnInvalid()`): an unreadable IBAN is left out silently.
        $tenant = TenantRef::default();
        $store  = $this->createStub(InvoiceStoreInterface::class);
        $store->method('issuer')->willReturn(new IssuerRecord('default', ['legal_name' => 'S'], 'broken', null, 30, null, new DateTimeImmutable(), null));
        $box = new SodiumSecretBox(['k1' => 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=']);

        self::assertNull((new KitIssuerProvider($store, $box))->issuerOf($tenant)?->iban);
    }
}
