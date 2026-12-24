<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection;

use LogicException;
use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Access\SessionCaller;
use Nowo\InvoiceKitBundle\Application\DeliveryService;
use Nowo\InvoiceKitBundle\Application\DeliveryServiceInterface;
use Nowo\InvoiceKitBundle\Application\DocumentService;
use Nowo\InvoiceKitBundle\Application\InvoiceAccess;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftService;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerService;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoicePaymentService;
use Nowo\InvoiceKitBundle\Application\InvoicePaymentServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoicePersonalData;
use Nowo\InvoiceKitBundle\Application\InvoicePersonalDataInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReader;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReminderService;
use Nowo\InvoiceKitBundle\Application\InvoiceReminderServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsService;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceTotalsBySeriesInterface;
use Nowo\InvoiceKitBundle\Application\Port\IdGeneratorInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceRateLimiterInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceTextsInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Application\ProformaService;
use Nowo\InvoiceKitBundle\Application\ProformaServiceInterface;
use Nowo\InvoiceKitBundle\Application\RectificationService;
use Nowo\InvoiceKitBundle\Application\RectificationServiceInterface;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\PayLinks;
use Nowo\InvoiceKitBundle\Application\Support\SeriesCatalogue;
use Nowo\InvoiceKitBundle\Bridge\ReportKit\ReportKitInvoiceRenderer;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceActorDirectoryInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceActorResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAuditSinkInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceBrandProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceFeatureGateInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSecretBoxInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSeriesProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSourceProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxIdValidatorInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxRateCatalogueInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceViesCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Tax\BuiltInTaxIdValidator;
use Nowo\InvoiceKitBundle\Domain\Tax\BundledTaxRateCatalogue;
use Nowo\InvoiceKitBundle\Infrastructure\Crypto\SodiumSecretBox;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\DatabaseDocumentStore;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\DoctrineInvoiceStore;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\DoctrineTransactionRunner;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\ImmutabilityGuard;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\InvoiceMetadataListener;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Command\ApiPurgeIdempotencyCommand;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Command\DocumentsRenderCommand;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Command\RemindersSendCommand;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Http\DomainExceptionListener;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\ConfiguredFeatureGate;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\ConfiguredSeriesProvider;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\KitIssuerProvider;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\LoggerAuditSink;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\NeutralBrandProvider;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\NullActorDirectory;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\NullViesChecker;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\RoleAccessChecker;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\SecurityActorResolver;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\SingleTenantResolver;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\SymfonyMailerSender;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\SymfonyRateLimiter;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\TranslatorTexts;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\UuidV7Generator;
use Nowo\InvoiceKitBundle\NowoInvoiceKitBundle;
use Nowo\TransactionDoctrine\ConnectionRepairer;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ReferenceConfigurator;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * The kit's services (only with `enabled: true`): default port adapters, persistence, the application services and
 * their interfaces (public), the commands and the HTTP listeners. Host ports are referenced by their configured service
 * id; the defaults otherwise.
 *
 * @internal
 */
final class ServiceDefinitions
{
    /** The ReportKit renderer's contract (an optional package). */
    public const REPORT_KIT = 'Nowo\\ReportKitBundle\\Contract\\PdfDocumentRendererInterface';

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the validated configuration
     */
    public static function register(ContainerConfigurator $container, array $config): void
    {
        /** @var array{feature: array{default_enabled: bool}, tenant_resolver: ?string, feature_gate: ?string, actor_directory: ?string, audit_sink: ?string, issue_participant: ?string, doctrine: array{entity_manager: ?string, table_prefix: string}, issuer: array{storage: string, provider: ?string}, series: array{provider: ?string, defaults: array<string, string>, labels: array<string, string>}, customers: array{provider: ?string}, money: array{default_currency: string, max_lines: int}, tax: array{rate_catalogue: ?string, tax_id_validator: ?string, exchange_rates: ?string, vies_checker: ?string}, documents: array{renderer: ?string, report_kit: bool, store: ?string, default_locale: string, stale_pending_seconds: int}, brand: array{provider: ?string}, mail: array{sender: ?string, symfony_mailer: array{enabled: bool, from: ?string}}, payments: array{link_provider: ?string, system_actor: string}, secrets: array{box: ?string, keys: array<string, string>, doctrine_encrypt: array{profile: ?string, key_id: string}}, rate_limits: array<string, array{limit: int, interval: string, limiter: ?string}>, retention: array{default_years: int, min_years: int}, ui: array{enabled: bool, settings_page: bool, layout: ?string}, api: array{enabled: bool, prefix: string, http: array{enabled: bool, authenticator: ?string}, mcp: array{allow_fiscal: bool}, idempotency_hours: int}, security: array{access_roles: list<string>, issue_roles: list<string>, manage_roles: list<string>, amounts_roles: list<string>, actor_resolver: ?string, access_checker: ?string, allow_unauthenticated: bool, deny_status: int}, conflict_response: array{retry_after: int}} $c */
        $c = $config;
        $s = $container->services();
        $p = NowoInvoiceKitBundle::ALIAS . '.';
        if ($c['issuer']['storage'] === 'kit' && $c['secrets']['box'] === null && $c['secrets']['keys'] === []) {
            throw new LogicException('nowo_invoice_kit stores the issuer IBAN sealed (issuer.storage: kit): configure secrets.keys (from %env()%) or secrets.box.');
        }
        $ref = static fn (?string $id, string $default): ReferenceConfigurator => service($id ?? $default);
        $opt = static fn (?string $id): ?ReferenceConfigurator => $id === null ? null : service($id);

        // Persistence.
        $s->set($p . 'connection_repairer', ConnectionRepairer::class)->args([null, service('logger')->nullOnInvalid()]);
        $s->set(DoctrineTransactionRunner::class)->args([service('doctrine'), service($p . 'write_unit'), $c['doctrine']['entity_manager'], service($p . 'connection_repairer')]);
        $s->alias(TransactionRunnerInterface::class, DoctrineTransactionRunner::class);
        $s->set(DoctrineInvoiceStore::class)->args([service(DoctrineTransactionRunner::class)]);
        $s->alias(InvoiceStoreInterface::class, DoctrineInvoiceStore::class);
        $s->set(DatabaseDocumentStore::class)->args([service(DoctrineTransactionRunner::class)]);
        $listener = $c['doctrine']['entity_manager'] === null ? [] : ['entity_manager' => $c['doctrine']['entity_manager']];
        $s->set(InvoiceMetadataListener::class)->args([$c['doctrine']['table_prefix']])->tag('doctrine.event_listener', ['event' => 'loadClassMetadata'] + $listener);
        $s->set(ImmutabilityGuard::class)->tag('doctrine.event_listener', ['event' => 'onFlush'] + $listener);

        // Default port adapters.
        $s->set(SingleTenantResolver::class);
        $s->set(ConfiguredFeatureGate::class)->args([$c['feature']['default_enabled']]);
        $s->set(SecurityActorResolver::class)->args([service('security.token_storage')->nullOnInvalid(), $c['security']['allow_unauthenticated']]);
        $s->set(RoleAccessChecker::class)->args([['view' => $c['security']['access_roles'], 'issue' => $c['security']['issue_roles'], 'manage' => $c['security']['manage_roles'], 'amounts_view' => $c['security']['amounts_roles']], service('security.authorization_checker')->nullOnInvalid(), $c['security']['allow_unauthenticated']]);
        $s->set(ConfiguredSeriesProvider::class)->args([$c['series']['defaults'], $c['series']['labels']]);
        $s->set(NeutralBrandProvider::class);
        $s->set(NullActorDirectory::class);
        $s->set(NullViesChecker::class)->args([service('clock')]);
        $s->set(LoggerAuditSink::class)->args([service('logger')->nullOnInvalid()]);
        $s->set(BuiltInTaxIdValidator::class);
        $s->set(BundledTaxRateCatalogue::class);
        $s->set(SodiumSecretBox::class)->args([$c['secrets']['keys']]);
        $s->set(UuidV7Generator::class);
        $s->set(TranslatorTexts::class)->args([service('translator')]);
        $s->set(KitIssuerProvider::class)->args([service(InvoiceStoreInterface::class), service(InvoiceSecretBoxInterface::class), service('logger')->nullOnInvalid()]);
        $factories = [];
        foreach ($c['rate_limits'] as $bucket => $limit) {
            if ($limit['limiter'] !== null) {
                $factories[$bucket] = service($limit['limiter']);
            } elseif ($limit['limit'] > 0) {
                $factories[$bucket] = inline_service(RateLimiterFactory::class)->args([
                    ['id' => 'nowo_invoice_kit_' . $bucket, 'policy' => 'sliding_window', 'limit' => $limit['limit'], 'interval' => $limit['interval']],
                    inline_service(CacheStorage::class)->args([service('cache.app')]),
                ]);
            }
        }
        $s->set(SymfonyRateLimiter::class)->args([$factories]);

        foreach ([
            InvoiceTenantResolverInterface::class   => $ref($c['tenant_resolver'], SingleTenantResolver::class),
            InvoiceFeatureGateInterface::class      => $ref($c['feature_gate'], ConfiguredFeatureGate::class),
            InvoiceActorResolverInterface::class    => $ref($c['security']['actor_resolver'], SecurityActorResolver::class),
            InvoiceAccessCheckerInterface::class    => $ref($c['security']['access_checker'], RoleAccessChecker::class),
            InvoiceSeriesProviderInterface::class   => $ref($c['series']['provider'], ConfiguredSeriesProvider::class),
            InvoiceBrandProviderInterface::class    => $ref($c['brand']['provider'], NeutralBrandProvider::class),
            InvoiceActorDirectoryInterface::class   => $ref($c['actor_directory'], NullActorDirectory::class),
            InvoiceAuditSinkInterface::class        => $ref($c['audit_sink'], LoggerAuditSink::class),
            InvoiceTaxIdValidatorInterface::class   => $ref($c['tax']['tax_id_validator'], BuiltInTaxIdValidator::class),
            InvoiceTaxRateCatalogueInterface::class => $ref($c['tax']['rate_catalogue'], BundledTaxRateCatalogue::class),
            InvoiceViesCheckerInterface::class      => $ref($c['tax']['vies_checker'], NullViesChecker::class),
            InvoiceSecretBoxInterface::class        => $ref($c['secrets']['box'], SodiumSecretBox::class),
            InvoiceIssuerProviderInterface::class   => $ref($c['issuer']['storage'] === 'provider' ? $c['issuer']['provider'] : null, KitIssuerProvider::class),
            InvoiceDocumentStoreInterface::class    => $ref($c['documents']['store'], DatabaseDocumentStore::class),
            IdGeneratorInterface::class             => service(UuidV7Generator::class),
            InvoiceTextsInterface::class            => service(TranslatorTexts::class),
            InvoiceRateLimiterInterface::class      => service(SymfonyRateLimiter::class),
        ] as $interface => $target) {
            $s->alias($interface, (string) $target)->public();
        }
        $renderer = $opt($c['documents']['renderer']);
        if (!$renderer instanceof ReferenceConfigurator && $c['documents']['report_kit']) {
            $s->set(ReportKitInvoiceRenderer::class)->args([service(self::REPORT_KIT)]);
            $renderer = service(ReportKitInvoiceRenderer::class);
        }
        $sender = $opt($c['mail']['sender']);
        if (!$sender instanceof ReferenceConfigurator && $c['mail']['symfony_mailer']['enabled']) {
            $s->set(SymfonyMailerSender::class)->args([service('mailer'), (string) $c['mail']['symfony_mailer']['from']]);
            $sender = service(SymfonyMailerSender::class);
        }
        $sources = tagged_iterator(InvoiceSourceProviderInterface::TAG);

        // Application.
        $s->set(SessionCaller::class)->args([service(InvoiceTenantResolverInterface::class), service(InvoiceActorResolverInterface::class), service(InvoiceAccessCheckerInterface::class)]);
        $s->alias(InvoiceCallerInterface::class, SessionCaller::class);
        $s->set(InvoiceAccess::class)->args([service(InvoiceCallerInterface::class), service(InvoiceFeatureGateInterface::class), service(InvoiceTenantResolverInterface::class), service('clock')])->public();
        $s->set(KitSupport::class)->args([service(InvoiceAccess::class), service(InvoiceStoreInterface::class), service(TransactionRunnerInterface::class), service(IdGeneratorInterface::class), service(InvoiceAuditSinkInterface::class), service('event_dispatcher')->nullOnInvalid(), service(InvoiceRateLimiterInterface::class)]);
        $s->set(SeriesCatalogue::class)->args([service(InvoiceSeriesProviderInterface::class), $c['series']['defaults'], $c['series']['labels']]);
        $s->set(DocumentService::class)->args([service(InvoiceStoreInterface::class), service(TransactionRunnerInterface::class), service(InvoiceDocumentStoreInterface::class), service(InvoiceBrandProviderInterface::class), service(InvoiceSecretBoxInterface::class), service(InvoiceAuditSinkInterface::class), service('clock'), $renderer, service('event_dispatcher')->nullOnInvalid(), service('logger')->nullOnInvalid()])->public();
        $s->set(InvoiceDraftService::class)->args([service(KitSupport::class), service(SeriesCatalogue::class), service(InvoiceIssuerProviderInterface::class), service(InvoiceTaxRateCatalogueInterface::class), service(InvoiceTextsInterface::class), service(InvoiceBrandProviderInterface::class), $sources, $opt($c['customers']['provider']), $opt($c['tax']['exchange_rates']), $renderer, $c['money']['default_currency'], $c['documents']['default_locale'], $c['money']['max_lines'], service(InvoiceViesCheckerInterface::class)])->public();
        $s->set(InvoiceIssuerService::class)->args([service(KitSupport::class), service(SeriesCatalogue::class), service(InvoiceIssuerProviderInterface::class), service(InvoiceTaxRateCatalogueInterface::class), service(InvoiceSecretBoxInterface::class), service(InvoiceTextsInterface::class), service(DocumentService::class), $sources, $opt($c['customers']['provider']), $opt($c['tax']['exchange_rates']), $opt($c['issue_participant']), service(InvoiceViesCheckerInterface::class)])->public();
        $s->set(RectificationService::class)->args([service(KitSupport::class), service(SeriesCatalogue::class), service(InvoiceIssuerProviderInterface::class), service(InvoiceTaxRateCatalogueInterface::class), $c['money']['max_lines']])->public();
        $s->set(ProformaService::class)->args([service(KitSupport::class), service(SeriesCatalogue::class), service(InvoiceIssuerProviderInterface::class), service(InvoiceTaxRateCatalogueInterface::class)])->public();
        $s->set(PayLinks::class)->args([$opt($c['payments']['link_provider']), service('logger')->nullOnInvalid()]);
        $s->set(DeliveryService::class)->args([service(KitSupport::class), service(InvoiceDocumentStoreInterface::class), service(InvoiceTextsInterface::class), $sender, $c['conflict_response']['retry_after'], service(PayLinks::class)])->public();
        $s->set(InvoicePaymentService::class)->args([service(KitSupport::class), service(PayLinks::class), $c['payments']['system_actor']])->public();
        $s->set(InvoiceReminderService::class)->args([service(KitSupport::class), service(InvoiceDocumentStoreInterface::class), service(InvoiceTextsInterface::class), $sender, service(PayLinks::class), $c['payments']['system_actor']])->public();
        $s->set(InvoiceReader::class)->args([service(KitSupport::class), service(SeriesCatalogue::class), service(InvoiceDocumentStoreInterface::class), service(InvoiceIssuerProviderInterface::class), $sources, service('logger')->nullOnInvalid(), service(InvoiceTaxRateCatalogueInterface::class)])->public();
        $s->set(InvoiceSettingsService::class)->args([service(KitSupport::class), service(InvoiceIssuerProviderInterface::class), service(InvoiceTaxIdValidatorInterface::class), service(InvoiceSecretBoxInterface::class), $c['issuer']['storage'] === 'kit', $c['retention']['default_years'], $c['retention']['min_years']])->public();
        $s->set(InvoicePersonalData::class)->args([service(InvoiceStoreInterface::class), service(TransactionRunnerInterface::class), service('clock')])->public();
        foreach ([
            InvoiceDraftServiceInterface::class    => InvoiceDraftService::class,
            InvoiceIssuerServiceInterface::class   => InvoiceIssuerService::class,
            DeliveryServiceInterface::class        => DeliveryService::class,
            InvoiceReaderInterface::class          => InvoiceReader::class,
            InvoiceTotalsBySeriesInterface::class  => InvoiceReader::class,
            InvoiceSettingsServiceInterface::class => InvoiceSettingsService::class,
            InvoicePersonalDataInterface::class    => InvoicePersonalData::class,
            RectificationServiceInterface::class   => RectificationService::class,
            ProformaServiceInterface::class        => ProformaService::class,
            InvoicePaymentServiceInterface::class  => InvoicePaymentService::class,
            InvoiceReminderServiceInterface::class => InvoiceReminderService::class,
        ] as $interface => $class) {
            $s->alias($interface, $class)->public();
        }

        // Console and HTTP.
        $s->set(DocumentsRenderCommand::class)->args([service(DocumentService::class), $c['documents']['stale_pending_seconds']])->tag('console.command');
        $s->set(RemindersSendCommand::class)->args([service(InvoiceReminderServiceInterface::class), service(InvoiceAccess::class), service('clock')])->tag('console.command');
        $s->set(DomainExceptionListener::class)->args([$c['security']['deny_status']])->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'onKernelException', 'priority' => 16]);
        if ($c['api']['enabled']) {
            $s->set(ApiPurgeIdempotencyCommand::class)->args([service(InvoiceStoreInterface::class), service(TransactionRunnerInterface::class), $c['api']['idempotency_hours']])->tag('console.command');
            ApiServiceDefinitions::register($container, $config);
        }
        if ($c['ui']['enabled']) {
            UiServiceDefinitions::register($container, $config);
        }
    }
}
