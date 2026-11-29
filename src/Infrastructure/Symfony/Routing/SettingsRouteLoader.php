<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Routing;

use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller\SettingsController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Route loader `nowo_invoice_kit_settings_ui` (contract §16): the settings page, mounted by the host where it wants
 * (apart from the invoices); no route with `ui.settings_page: false`.
 */
final class SettingsRouteLoader extends Loader
{
    /** Loader type. */
    public const TYPE = 'nowo_invoice_kit_settings_ui';

    /**
     * Wires the switch.
     */
    public function __construct(private readonly bool $enabled = true)
    {
        parent::__construct();
    }

    /**
     * The settings route (none when the settings page is off).
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if ($this->enabled) {
            $routes->add('nowo_invoice_kit_settings', new Route('/settings/invoicing', ['_controller' => SettingsController::class . '::settings'], [], [], '', [], ['GET', 'POST']));
        }

        return $routes;
    }

    /**
     * Whether this loader loads the resource type.
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}
