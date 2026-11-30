<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\InvoiceKitBundle\Api\InvoiceApiOperations;
use Nowo\InvoiceKitBundle\Api\InvoiceApiOperationsInterface;
use Nowo\InvoiceKitBundle\Application\DeliveryService;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftService;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerService;
use Nowo\InvoiceKitBundle\Application\InvoiceReader;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceRateLimiterInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceActorResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceFeatureGateInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api\InvoiceApiAuthenticatorInterface;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api\InvoiceApiController;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api\InvoiceApiRouteLoader;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api\SecurityUserInvoiceApiAuthenticator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The services of the API (`api.enabled`): the operations layer (public, for the host's agent tools) and, with
 * `api.http.enabled`, the authenticator, the JSON controller and the route loader `nowo_invoice_kit_api`.
 *
 * @internal
 */
final class ApiServiceDefinitions
{
    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the validated configuration
     */
    public static function register(ContainerConfigurator $container, array $config): void
    {
        /** @var array{api: array{prefix: string, http: array{enabled: bool, authenticator: ?string}, mcp: array{allow_fiscal: bool}}, security: array{deny_status: int}, conflict_response: array{retry_after: int}} $c */
        $c = $config;
        $s = $container->services();
        $s->set(InvoiceApiOperations::class)->args([
            service(InvoiceDraftService::class),
            service(InvoiceIssuerService::class),
            service(DeliveryService::class),
            service(InvoiceReader::class),
            service(InvoiceAccessCheckerInterface::class),
            service(InvoiceFeatureGateInterface::class),
            service(InvoiceStoreInterface::class),
            service(TransactionRunnerInterface::class),
            service(InvoiceRateLimiterInterface::class),
            service('clock'),
            $c['security']['deny_status'],
            $c['api']['mcp']['allow_fiscal'],
            $c['conflict_response']['retry_after'],
            service('logger')->nullOnInvalid(),
        ])->public();
        $s->alias(InvoiceApiOperationsInterface::class, InvoiceApiOperations::class)->public();
        if (!$c['api']['http']['enabled']) {
            return;
        }
        $s->set(SecurityUserInvoiceApiAuthenticator::class)->args([service(InvoiceActorResolverInterface::class), service(InvoiceTenantResolverInterface::class)]);
        $s->alias(InvoiceApiAuthenticatorInterface::class, $c['api']['http']['authenticator'] ?? SecurityUserInvoiceApiAuthenticator::class);
        $s->set(InvoiceApiController::class)->args([service(InvoiceApiOperations::class), service(InvoiceApiAuthenticatorInterface::class), service(InvoiceTenantResolverInterface::class)])->public()->tag('controller.service_arguments');
        $s->set(InvoiceApiRouteLoader::class)->args([$c['api']['prefix'] . '/invoicing/v1'])->tag('routing.loader');
    }
}
