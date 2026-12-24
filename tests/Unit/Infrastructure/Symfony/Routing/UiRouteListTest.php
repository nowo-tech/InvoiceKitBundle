<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Infrastructure\Symfony\Routing;

use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller\InvoiceController;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller\PaymentController;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller\SettingsController;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Routing\InvoiceRouteLoader;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Routing\SettingsRouteLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;

use function array_keys;
use function array_map;
use function str_contains;

/**
 * The generated route list of the UI loaders (REQ-SF-004 rule 8: programmatic loaders are pinned by this test): names,
 * paths, methods, controllers and the id requirement, exactly as contract §16 lists them.
 */
final class UiRouteListTest extends TestCase
{
    public function testInvoiceRoutes(): void
    {
        $loader = new InvoiceRouteLoader();
        self::assertTrue($loader->supports('.', 'nowo_invoice_kit_ui'));
        self::assertFalse($loader->supports('.', 'nowo_invoice_kit_settings_ui'));
        $expected = [
            'nowo_invoice_kit_list'     => ['/invoices', ['GET'], 'list'],
            'nowo_invoice_kit_new'      => ['/invoices/new', ['GET', 'POST'], 'create'],
            'nowo_invoice_kit_show'     => ['/invoices/{id}', ['GET'], 'show'],
            'nowo_invoice_kit_edit'     => ['/invoices/{id}/edit', ['GET', 'POST'], 'edit'],
            'nowo_invoice_kit_preview'  => ['/invoices/{id}/preview.pdf', ['GET'], 'preview'],
            'nowo_invoice_kit_issue'    => ['/invoices/{id}/issue', ['GET', 'POST'], 'issue'],
            'nowo_invoice_kit_pdf'      => ['/invoices/{id}/pdf', ['GET'], 'pdf'],
            'nowo_invoice_kit_send'     => ['/invoices/{id}/send', ['GET', 'POST'], 'send'],
            'nowo_invoice_kit_delete'   => ['/invoices/{id}/delete', ['POST'], 'delete'],
            'nowo_invoice_kit_notes'    => ['/invoices/{id}/internal-notes', ['POST'], 'notes'],
            'nowo_invoice_kit_rectify'  => ['/invoices/{id}/rectify', ['GET', 'POST'], 'rectify'],
            'nowo_invoice_kit_convert'  => ['/invoices/{id}/convert', ['POST'], 'convert'],
            'nowo_invoice_kit_withdraw' => ['/invoices/{id}/withdraw', ['POST'], 'withdraw'],
            // Block D: the payment pages (PaymentController).
            'nowo_invoice_kit_payment_new'  => ['/invoices/{id}/payments/new', ['GET', 'POST'], 'record'],
            'nowo_invoice_kit_mark_paid'    => ['/invoices/{id}/mark-paid', ['GET', 'POST'], 'markPaid'],
            'nowo_invoice_kit_payment_void' => ['/invoices/{id}/payments/{payment}/void', ['GET', 'POST'], 'void'],
        ];
        $routes = $loader->load('.');
        self::assertSame(array_keys($expected), array_keys($routes->all()));
        foreach ($expected as $name => [$path, $methods, $action]) {
            $route = $routes->get($name);
            self::assertInstanceOf(Route::class, $route);
            self::assertSame($path, $route->getPath(), $name);
            self::assertSame($methods, $route->getMethods(), $name);
            $controller = str_contains($path, 'pay') || str_contains($path, 'paid') ? PaymentController::class : InvoiceController::class;
            self::assertSame($controller . '::' . $action, $route->getDefault('_controller'), $name);
            $requirements = str_contains($path, '{id}') ? ['id' => InvoiceRouteLoader::ID] : [];
            if (str_contains($path, '{payment}')) {
                $requirements['payment'] = InvoiceRouteLoader::ID;
            }
            self::assertSame($requirements, $route->getRequirements(), $name);
        }
    }

    public function testSettingsRoutes(): void
    {
        $loader = new SettingsRouteLoader();
        self::assertTrue($loader->supports('.', 'nowo_invoice_kit_settings_ui'));
        self::assertFalse($loader->supports('.', 'nowo_invoice_kit_ui'));
        $routes = $loader->load('.');
        self::assertSame(['nowo_invoice_kit_settings'], array_keys($routes->all()));
        $route = $routes->get('nowo_invoice_kit_settings');
        self::assertInstanceOf(Route::class, $route);
        self::assertSame('/settings/invoicing', $route->getPath());
        self::assertSame(['GET', 'POST'], $route->getMethods());
        self::assertSame(SettingsController::class . '::settings', $route->getDefault('_controller'));
        // `ui.settings_page: false`: no route.
        self::assertSame([], array_map(static fn (Route $r): string => $r->getPath(), (new SettingsRouteLoader(false))->load('.')->all()));
    }
}
