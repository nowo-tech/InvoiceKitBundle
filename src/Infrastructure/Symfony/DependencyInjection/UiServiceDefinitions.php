<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\InvoiceKitBundle\Application\DeliveryServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceAccess;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoicePaymentServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Application\ProformaServiceInterface;
use Nowo\InvoiceKitBundle\Application\RectificationServiceInterface;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller\InvoiceController;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller\PaymentController;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller\SettingsController;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller\UiSupport;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\DraftLineType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\DraftType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\InvoiceFilterType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\IssuerType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\IssueType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\NotesType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\PaymentType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\RectifyType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\SendType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\SettingsType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\SourceType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\VoidPaymentType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Routing\InvoiceRouteLoader;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Routing\SettingsRouteLoader;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The services of the pages (`ui.enabled`): the two route loaders, the controllers, the form types and the UI helper.
 *
 * @internal
 */
final class UiServiceDefinitions
{
    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the validated configuration
     */
    public static function register(ContainerConfigurator $container, array $config): void
    {
        /** @var array{ui: array{settings_page: bool, layout: ?string}, money: array{default_currency: string}, documents: array{default_locale: string}} $c */
        $c = $config;
        $s = $container->services();
        $s->set(InvoiceRouteLoader::class)->tag('routing.loader');
        $s->set(SettingsRouteLoader::class)->args([$c['ui']['settings_page']])->tag('routing.loader');
        $s->set(UiSupport::class)->args([service('twig'), service('form.factory'), service('router'), service('translator'), service('security.csrf.token_manager'), $c['ui']['layout']]);
        $s->set(InvoiceController::class)->args([
            service(UiSupport::class),
            service(InvoiceReaderInterface::class),
            service(InvoiceDraftServiceInterface::class),
            service(InvoiceIssuerServiceInterface::class),
            service(DeliveryServiceInterface::class),
            service(InvoiceAccess::class),
            service('clock'),
            service(RectificationServiceInterface::class),
            service(ProformaServiceInterface::class),
            $c['money']['default_currency'],
            $c['documents']['default_locale'],
            service(InvoicePaymentServiceInterface::class),
        ])->public()->tag('controller.service_arguments');
        $s->set(PaymentController::class)->args([service(UiSupport::class), service(InvoiceReaderInterface::class), service(InvoicePaymentServiceInterface::class), service(InvoiceAccess::class)])->public()->tag('controller.service_arguments');
        $s->set(SettingsController::class)->args([service(UiSupport::class), service(InvoiceSettingsServiceInterface::class)])->public()->tag('controller.service_arguments');
        foreach ([InvoiceFilterType::class, DraftType::class, DraftLineType::class, IssueType::class, SendType::class, NotesType::class, SettingsType::class, IssuerType::class, SourceType::class, RectifyType::class, PaymentType::class, VoidPaymentType::class] as $type) {
            $s->set($type)->tag('form.type');
        }
    }
}
