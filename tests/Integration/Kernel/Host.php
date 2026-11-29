<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Kernel;

use Closure;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Host kinds of the tests (REQ-ARCH-001): the standard host (a private entity manager `nowo_invoice_kit` on the default
 * connection) and the shared host (the default entity manager only, `doctrine.entity_manager: null`).
 */
final class Host
{
    /**
     * The standard host: default + private entity manager, one connection.
     *
     * @return Closure(ContainerConfigurator, string): void
     */
    public static function standard(): Closure
    {
        return static function (ContainerConfigurator $container, string $url): void {
            $container->extension('doctrine', [
                'dbal' => ['url' => $url],
                'orm'  => ['default_entity_manager' => 'default', 'entity_managers' => ['default' => ['connection' => 'default'], 'nowo_invoice_kit' => ['connection' => 'default']]],
            ]);
        };
    }

    /**
     * The shared host: the default entity manager only.
     *
     * @return Closure(ContainerConfigurator, string): void
     */
    public static function shared(): Closure
    {
        return static function (ContainerConfigurator $container, string $url): void {
            $container->extension('doctrine', [
                'dbal' => ['url' => $url],
                'orm'  => ['entity_managers' => ['default' => ['connection' => 'default']]],
            ]);
        };
    }
}
