<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api;

use Nowo\InvoiceKitBundle\Api\InvoiceApiOperation;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function str_replace;

/**
 * Route type `nowo_invoice_kit_api`: the JSON API under `<api.prefix>/invoicing/v1` (the loader adds the base,
 * `nowo_invoice_kit.api_path`; the host imports it without a prefix). Registered only with `api.http.enabled`.
 * Stateless.
 */
final class InvoiceApiRouteLoader extends Loader
{
    /** Route type. */
    public const TYPE = 'nowo_invoice_kit_api';

    /** Request attribute naming the operation. */
    public const OPERATION = '_nowo_invoice_kit_api_operation';

    /**
     * Every route: [method, path, operation].
     *
     * @var list<array{0: string, 1: string, 2: InvoiceApiOperation}>
     */
    public const ROUTES = [
        ['GET', '/invoices', InvoiceApiOperation::InvoicesList],
        ['POST', '/invoices', InvoiceApiOperation::DraftCreate],
        ['GET', '/invoices/{id}', InvoiceApiOperation::InvoiceGet],
        ['PATCH', '/invoices/{id}', InvoiceApiOperation::DraftUpdate],
        ['DELETE', '/invoices/{id}', InvoiceApiOperation::DraftDelete],
        ['GET', '/invoices/{id}/pdf', InvoiceApiOperation::InvoicePdf],
        ['POST', '/invoices/{id}/issue', InvoiceApiOperation::InvoiceIssue],
        ['POST', '/invoices/{id}/send', InvoiceApiOperation::InvoiceSend],
        ['GET', '/series', InvoiceApiOperation::SeriesList],
        ['GET', '/series/totals', InvoiceApiOperation::SeriesTotals],
        ['GET', '/sources/{type}/{id}/ledger', InvoiceApiOperation::SourceLedger],
    ];

    /**
     * Wires the base path (`<api.prefix>/invoicing/v1`).
     */
    public function __construct(private readonly string $basePath)
    {
        parent::__construct();
    }

    /**
     * Loads the routes.
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        foreach (self::ROUTES as [$method, $path, $operation]) {
            $routes->add('nowo_invoice_kit_api_' . str_replace('.', '_', $operation->value), new Route(
                $this->basePath . $path,
                ['_controller' => InvoiceApiController::class . '::handle', self::OPERATION => $operation->value, '_format' => 'json'],
                ['id' => '[^/]+', 'type' => '[a-z][a-z0-9_.-]{0,63}'],
                [],
                '',
                [],
                [$method],
            ));
        }

        return $routes;
    }

    /**
     * Whether the resource type is this loader's.
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}
