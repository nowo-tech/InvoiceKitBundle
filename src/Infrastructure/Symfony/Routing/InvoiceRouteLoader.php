<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Routing;

use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller\InvoiceController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Route loader `nowo_invoice_kit_ui` (contract §16): the invoice pages, imported by the host under its own prefix
 * (`{resource: ., type: nowo_invoice_kit_ui}`). Route names `nowo_invoice_kit_*`.
 */
final class InvoiceRouteLoader extends Loader
{
    /** Loader type. */
    public const TYPE = 'nowo_invoice_kit_ui';

    /** Requirement of an invoice id. */
    public const ID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /**
     * The invoice routes.
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        $c      = InvoiceController::class . '::';
        $id     = ['id' => self::ID];
        foreach ([
            'list'     => ['/invoices', 'list', ['GET'], []],
            'new'      => ['/invoices/new', 'create', ['GET', 'POST'], []],
            'show'     => ['/invoices/{id}', 'show', ['GET'], $id],
            'edit'     => ['/invoices/{id}/edit', 'edit', ['GET', 'POST'], $id],
            'preview'  => ['/invoices/{id}/preview.pdf', 'preview', ['GET'], $id],
            'issue'    => ['/invoices/{id}/issue', 'issue', ['GET', 'POST'], $id],
            'pdf'      => ['/invoices/{id}/pdf', 'pdf', ['GET'], $id],
            'send'     => ['/invoices/{id}/send', 'send', ['GET', 'POST'], $id],
            'delete'   => ['/invoices/{id}/delete', 'delete', ['POST'], $id],
            'notes'    => ['/invoices/{id}/internal-notes', 'notes', ['POST'], $id],
            'rectify'  => ['/invoices/{id}/rectify', 'rectify', ['GET', 'POST'], $id],
            'convert'  => ['/invoices/{id}/convert', 'convert', ['POST'], $id],
            'withdraw' => ['/invoices/{id}/withdraw', 'withdraw', ['POST'], $id],
        ] as $name => [$path, $action, $methods, $requirements]) {
            $routes->add('nowo_invoice_kit_' . $name, new Route($path, ['_controller' => $c . $action], $requirements, [], '', [], $methods));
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
