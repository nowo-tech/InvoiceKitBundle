<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Domain\Numbering\NumberFormat;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\Text;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

use function array_keys;
use function base64_decode;
use function implode;
use function is_string;
use function mb_strlen;
use function preg_match;
use function strlen;
use function trim;

/**
 * The strict configuration tree of `nowo_invoice_kit` (REQ-SF-006, contract §18): unknown keys fail, every key has its
 * documented default, number formats are validated at compile time with the runtime's {@see NumberFormat}. Everything
 * is off by default (FR-001: no services, routes or mapping while `enabled` is false).
 */
final class ConfigurationTree
{
    /** A secret key id. */
    public const KEY_ID = '/\A[a-z0-9_-]{1,16}\z/D';

    /** An `%env()%` placeholder of the container build (resolved at runtime, where the secret box checks the key). */
    private const ENV_PLACEHOLDER = '/\Aenv_[0-9a-f]{16}_\w+_[0-9a-f]{32}\z/D';

    /**
     * Fills the root node.
     */
    public static function define(ArrayNodeDefinition $root): void
    {
        $c = $root->addDefaultsIfNotSet()->children();
        $c->booleanNode('enabled')->defaultFalse()->info('FR-001: no services, routes, mapping or menu while false.')->end();
        $c->arrayNode('feature')->addDefaultsIfNotSet()->children()
            ->booleanNode('default_enabled')->defaultFalse()->info('ConfiguredFeatureGate: invoicing on for every tenant.')->end()
        ->end()->end();
        foreach (['tenant_resolver' => 'InvoiceTenantResolverInterface; null = one tenant "default"', 'feature_gate' => 'InvoiceFeatureGateInterface; null = feature.default_enabled', 'actor_directory' => 'InvoiceActorDirectoryInterface; null = ids only', 'audit_sink' => 'InvoiceAuditSinkInterface; null = a PSR log line', 'issue_participant' => 'InvoiceIssueParticipantInterface (runs inside the issue unit; block C); null = none'] as $key => $info) {
            $c->scalarNode($key)->defaultNull()->info('Service id of an ' . $info . '.')->end();
        }
        $c->arrayNode('doctrine')->addDefaultsIfNotSet()->children()
            ->scalarNode('entity_manager')->defaultValue('nowo_invoice_kit')->info('The private entity manager (declared by the host); null = the default entity manager with explicit transactions (never flushed for the host).')->end()
            ->scalarNode('table_prefix')->defaultValue('nowo_')
                ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $v) !== 1)->thenInvalid('table_prefix must be 1-16 characters of a-z, 0-9 or "_", starting with a letter.')->end()
            ->end()
        ->end()->end();
        $c->arrayNode('issuer')->addDefaultsIfNotSet()->children()
            ->enumNode('storage')->values(['kit', 'provider'])->defaultValue('kit')->info('kit: the kit stores the issuer (IBAN sealed) and its settings page edits it; provider: issuer.provider gives it.')->end()
            ->scalarNode('provider')->defaultNull()->info('Service id of an InvoiceIssuerProviderInterface (required with storage: provider).')->end()
        ->end()->validate()->ifTrue(static fn (array $v): bool => $v['storage'] === 'provider' && !is_string($v['provider']))->thenInvalid('issuer.storage: provider needs issuer.provider.')->end()->end();
        $series = $c->arrayNode('series')->addDefaultsIfNotSet()->children();
        $series->scalarNode('provider')->defaultNull()->info('Service id of an InvoiceSeriesProviderInterface; null = one series "default" per type on series.defaults.');
        $defaults = $series->arrayNode('defaults')->addDefaultsIfNotSet()->children();
        foreach (['invoice' => 'F{YYYY}-{NUM:5}', 'rectifying' => 'R{YYYY}-{NUM:5}', 'proforma' => 'P{YYYY}-{NUM:5}'] as $type => $format) {
            $defaults->scalarNode($type)->defaultValue($format)
                ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || NumberFormat::validate($v) !== [])->then(static function (mixed $v): never {
                    throw new InvalidArgumentException('Invalid number format "' . (is_string($v) ? $v : '') . '": ' . implode(', ', is_string($v) ? NumberFormat::validate($v) : ['error.number_format_token']) . '.');
                })->end()
            ->end();
        }
        $defaults->end()->end();
        // The labels of the default series (shown on pages and the PDF, snapshotted on each invoice); never the format.
        $labels = $series->arrayNode('labels')->addDefaultsIfNotSet()->children();
        foreach (['invoice' => 'Invoices', 'rectifying' => 'Rectifying invoices', 'proforma' => 'Pro-forma invoices'] as $type => $label) {
            $labels->scalarNode($type)->defaultValue($label)
                ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || trim($v) === '' || mb_strlen($v) > 100 || preg_match('/[\x00-\x1F\x7F]/', $v) === 1)->thenInvalid('series.labels: one line of 1 to 100 characters.')->end()
            ->end();
        }
        $labels->end()->end();
        $series->end()->end();
        $c->arrayNode('customers')->addDefaultsIfNotSet()->children()
            ->scalarNode('provider')->defaultNull()->info('Service id of an InvoiceCustomerProviderInterface; null = the customer is typed on the draft.')->end()
        ->end()->end();
        $c->arrayNode('money')->addDefaultsIfNotSet()->children()
            ->scalarNode('default_currency')->defaultValue('EUR')->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || !Currency::isKnown($v))->thenInvalid('money.default_currency must be an ISO 4217 code.')->end()->end()
            ->integerNode('max_lines')->defaultValue(500)->min(1)->max(2000)->end()
        ->end()->end();
        $c->arrayNode('tax')->addDefaultsIfNotSet()->children()
            ->scalarNode('rate_catalogue')->defaultNull()->info('Service id of an InvoiceTaxRateCatalogueInterface; null = the bundled Spanish rates.')->end()
            ->scalarNode('tax_id_validator')->defaultNull()->info('Service id of an InvoiceTaxIdValidatorInterface; null = the bundled validator.')->end()
            ->scalarNode('exchange_rates')->defaultNull()->info('Service id of an InvoiceExchangeRateProviderInterface; null = the rate is typed on the draft.')->end()
            ->scalarNode('vies_checker')->defaultNull()->info('Service id of an InvoiceViesCheckerInterface (block B); null = every answer "unavailable" (no reverse charge without a confirmation).')->end()
        ->end()->end();
        $c->arrayNode('documents')->addDefaultsIfNotSet()->children()
            ->scalarNode('renderer')->defaultNull()->info('Service id of an InvoiceDocumentRendererInterface; null = ReportKit with report_kit: true, else none (documents stay failed until a renderer exists).')->end()
            ->booleanNode('report_kit')->defaultFalse()->info('Render through ReportKit\'s closed PDF runner (nowo-tech/report-kit-bundle installed).')->end()
            ->scalarNode('store')->defaultNull()->info('Service id of an InvoiceDocumentStoreInterface; null = the database blob table.')->end()
            ->enumNode('default_locale')->values(CustomerSnapshot::LOCALES)->defaultValue('en')->end()
            ->integerNode('stale_pending_seconds')->defaultValue(300)->min(30)->max(86400)->info('The render command retries failed documents and pending ones older than this (an in-flight render is left alone).')->end()
        ->end()->end();
        $c->arrayNode('brand')->addDefaultsIfNotSet()->children()
            ->scalarNode('provider')->defaultNull()->info('Service id of an InvoiceBrandProviderInterface; null = the neutral brand.')->end()
        ->end()->end();
        $c->arrayNode('mail')->addDefaultsIfNotSet()->children()
            ->scalarNode('sender')->defaultNull()->info('Service id of an InvoiceMailSenderInterface; null = the Symfony Mailer adapter when enabled, else none (Send answers 503 INV_009).')->end()
            ->arrayNode('symfony_mailer')->addDefaultsIfNotSet()->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->scalarNode('from')->defaultNull()->info('The From address (required when enabled).')->end()
            ->end()->validate()->ifTrue(static fn (array $v): bool => $v['enabled'] === true && !is_string($v['from']))->thenInvalid('mail.symfony_mailer.enabled needs mail.symfony_mailer.from.')->end()->end()
        ->end()->end();
        $c->arrayNode('payments')->addDefaultsIfNotSet()->info('Block D: payments, reminders and the Pay link. The kit stores no gateway key and moves no money.')->children()
            ->scalarNode('link_provider')->defaultNull()->info('Service id of an InvoicePaymentLinkProviderInterface (the host\'s online Pay link); null = no link.')->end()
            ->scalarNode('system_actor')->defaultValue('system')->info('The actor of the reminder sweep and of the gateway payments (recordFromGateway()).')
                ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || !Text::isLine($v, 128))->thenInvalid('payments.system_actor is one line of 1 to 128 characters.')->end()->end()
        ->end()->end();
        $c->arrayNode('secrets')->addDefaultsIfNotSet()->children()
            ->scalarNode('box')->defaultNull()->info('Service id of an InvoiceSecretBoxInterface (Nowo\\InvoiceKitBundle\\Bridge\\DoctrineEncrypt\\DoctrineEncryptInvoiceSecretBox for DoctrineEncrypt); null = libsodium with secrets.keys. With issuer.storage: kit one of the two is required (the container build fails otherwise).')->end()
            ->arrayNode('doctrine_encrypt')->addDefaultsIfNotSet()->info('The DoctrineEncrypt box (secrets.box: DoctrineEncryptInvoiceSecretBox).')->children()
                ->scalarNode('profile')->defaultNull()->info('The DoctrineEncrypt encryptor profile; null = its default.')->end()
                ->scalarNode('key_id')->defaultValue('v1')->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match(self::KEY_ID, $v) !== 1)->thenInvalid('secrets.doctrine_encrypt.key_id is 1-16 characters of a-z, 0-9, "_" or "-".')->end()->end()
            ->end()->end()
            ->arrayNode('keys')->info('key id => base64 32-byte key (sodium_crypto_aead_xchacha20poly1305_ietf_keygen); the first one seals, all open. Never committed: use %env()%.')
                ->useAttributeAsKey('id')->scalarPrototype()->end()
                ->validate()->ifTrue(static fn (array $v): bool => !self::keys($v))->thenInvalid('secrets.keys maps ids (a-z, 0-9, "_", "-", at most 16) to base64 32-byte keys.')->end()
            ->end()
        ->end()->end();
        $limits = $c->arrayNode('rate_limits')->addDefaultsIfNotSet()->info('429 + Retry-After (RATE_001) per tenant and actor (the API: per token). A bucket is {limit, interval} on Symfony RateLimiter (sliding window, cache.app), or limiter: the service id of a host RateLimiterFactory; limit 0 = off.')->children();
        foreach (['send' => [20, '1 hour'], 'preview' => [30, '1 minute'], 'issue' => [60, '1 minute'], 'pdf' => [120, '1 minute'], 'api' => [600, '1 minute']] as $bucket => [$limit, $interval]) {
            $limits->arrayNode($bucket)->addDefaultsIfNotSet()->children()
                ->integerNode('limit')->defaultValue($limit)->min(0)->max(100000)->end()
                ->scalarNode('interval')->defaultValue($interval)->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/\A[1-9][0-9]{0,4} (second|minute|hour|day)s?\z/D', $v) !== 1)->thenInvalid('An interval is like "1 minute" or "2 hours".')->end()->end()
                ->scalarNode('limiter')->defaultNull()->info('Service id of a host Symfony RateLimiterFactory for this bucket.')->end()
            ->end()->end();
        }
        $limits->end()->end();
        $c->arrayNode('retention')->addDefaultsIfNotSet()->children()
            ->integerNode('default_years')->defaultValue(6)->min(4)->max(30)->info('Years after the end of the year of issue (Código de Comercio art. 30).')->end()
            ->integerNode('min_years')->defaultValue(4)->min(4)->max(30)->end()
        ->end()->end();
        $c->arrayNode('ui')->addDefaultsIfNotSet()->children()
            ->booleanNode('enabled')->defaultFalse()->info('The invoice pages (route loader nowo_invoice_kit_ui) and the settings page (route loader nowo_invoice_kit_settings_ui), each mounted by the host where it wants.')->end()
            ->booleanNode('settings_page')->defaultTrue()->info('false: no settings routes (a host with its own issuer / settings page).')->end()
            ->scalarNode('layout')->defaultNull()->info('The host\'s base template for the pages; null = UiKit\'s.')->end()
        ->end()->end();
        $api = $c->arrayNode('api')->addDefaultsIfNotSet()->children();
        $api->booleanNode('enabled')->defaultFalse()->info('The operations layer (the in-process door for MCP host tools).')->end();
        $api->scalarNode('prefix')->defaultValue('/api')->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('#\A(/[a-z0-9][a-z0-9_-]*)*\z#D', $v) !== 1)->thenInvalid('api.prefix is a path like /api.')->end()->end();
        $api->arrayNode('http')->addDefaultsIfNotSet()->children()
            ->booleanNode('enabled')->defaultFalse()->info('The JSON API under <prefix>/invoicing/v1 (route loader nowo_invoice_kit_api; Q-IK-24: off by default).')->end()
            ->scalarNode('authenticator')->defaultNull()->info('Service id of an InvoiceApiAuthenticatorInterface; null = the signed-in user with the grants of the access checker.')->end()
        ->end()->end();
        $api->arrayNode('mcp')->addDefaultsIfNotSet()->children()
            ->booleanNode('allow_fiscal')->defaultFalse()->info('Q-IK-16: invoice_issue / invoice_send on the MCP channel (they also need the fiscal tick of the token).')->end()
        ->end()->end();
        $api->integerNode('idempotency_hours')->defaultValue(24)->min(1)->max(168)->end();
        $api->end()->end();
        $security = $c->arrayNode('security')->addDefaultsIfNotSet()->children();
        foreach (['access_roles' => 'view: lists, pages, PDFs', 'issue_roles' => 'issue: drafts, issue, send', 'manage_roles' => 'manage: issuer and settings (alone, no amounts there)', 'amounts_roles' => 'amounts_view: needed with view and issue (an invoice is all amounts)'] as $key => $info) {
            $security->arrayNode($key)->info($info . '. At least one role.')->scalarPrototype()->cannotBeEmpty()->end()->defaultValue(['ROLE_ADMIN'])->requiresAtLeastOneElement()->end();
        }
        $security->scalarNode('actor_resolver')->defaultNull()->info('Service id of an InvoiceActorResolverInterface; null = the signed-in user identifier.')->end();
        $security->scalarNode('access_checker')->defaultNull()->info('Service id of an InvoiceAccessCheckerInterface (the host maps its permission keys); null = these role lists.')->end();
        $security->booleanNode('allow_unauthenticated')->defaultFalse()->info('DEV/DEMO only: every permission granted to an "anonymous" actor. Refused when kernel.environment is prod.')->end();
        $security->enumNode('deny_status')->values([404, 403])->defaultValue(404)->info('Q-IK-20: the answer to a missing permission.')->end();
        $security->end()->end();
        $c->arrayNode('conflict_response')->addDefaultsIfNotSet()->children()
            ->integerNode('retry_after')->defaultValue(2)->min(1)->max(60)->info('Retry-After seconds of CONFLICT_001 and INV_011.')->end()
        ->end()->end();
        $c->end();
    }

    /**
     * Whether a key map is valid. A key given as `%env()%` is a placeholder at build time: only its id is checked here,
     * the secret box refuses a value that is not a base64 32-byte key when it first uses it.
     *
     * @param array<mixed> $keys
     */
    public static function keys(array $keys): bool
    {
        foreach ($keys as $id => $key) {
            if (!is_string($id) || preg_match(self::KEY_ID, $id) !== 1 || !is_string($key)) {
                return false;
            }
            if (preg_match(self::ENV_PLACEHOLDER, $key) === 1) {
                continue;
            }
            $raw = base64_decode($key, true);
            if ($raw === false || strlen($raw) !== 32) {
                return false;
            }
        }

        return true;
    }

    /**
     * The key ids of a validated map, in order.
     *
     * @param array<mixed> $keys
     *
     * @return list<string>
     */
    public static function keyIds(array $keys): array
    {
        $ids = [];
        foreach (array_keys($keys) as $id) {
            $ids[] = (string) $id;
        }

        return $ids;
    }
}
