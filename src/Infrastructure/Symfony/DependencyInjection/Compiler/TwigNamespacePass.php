<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function dirname;
use function is_dir;
use function is_string;
use function str_replace;

/**
 * Registers the `@NowoInvoiceKitBundle` Twig namespace (REQ-TWIG-002) with exactly the paths Symfony gives the namespace
 * it derives from the bundle name (`NowoInvoiceKit`): host `twig.paths` entries for `NowoInvoiceKit`, the override
 * directory `<twig.default_path>/bundles/NowoInvoiceKitBundle/`, the bundle views, and the `!` variants. Since 0.3.0
 * those calls are moved, in place and in order, to the new name: the deprecated `@NowoInvoiceKit` alias of 0.2.0 is no
 * longer registered, and every host override keeps applying under `@NowoInvoiceKitBundle`.
 * When Symfony registered nothing for the old namespace, the bundle views (behind
 * `%kernel.project_dir%/templates/bundles/NowoInvoiceKitBundle/` when it exists) are registered instead.
 *
 * @internal
 */
final class TwigNamespacePass implements CompilerPassInterface
{
    /** The Twig namespace of the bundle templates (= bundle class name and translation domain). */
    public const TWIG_NAMESPACE = 'NowoInvoiceKitBundle';

    /** The namespace Symfony derives from the bundle name; moved to {@see self::TWIG_NAMESPACE} (alias removed in 0.3.0). */
    public const LEGACY_NAMESPACE = 'NowoInvoiceKit';

    /**
     * Moves the derived namespace paths to the bundle namespace (or adds the views) when TwigBundle is installed.
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('twig.loader.native_filesystem')) {
            return;
        }
        $loader = $container->getDefinition('twig.loader.native_filesystem');
        $map    = [self::LEGACY_NAMESPACE => self::TWIG_NAMESPACE, '!' . self::LEGACY_NAMESPACE => '!' . self::TWIG_NAMESPACE];
        $moved  = false;
        $out    = [];
        /** @var list<array{0: string, 1: list<mixed>, 2?: bool}> $calls */
        $calls = $loader->getMethodCalls();
        foreach ($calls as $call) {
            $path      = $call[1][0] ?? null;
            $namespace = $call[1][1] ?? null;
            if ($call[0] === 'addPath' && is_string($path) && is_string($namespace) && isset($map[$namespace])) {
                $call[1][1] = $map[$namespace];
                $moved      = true;
            }
            $out[] = $call;
        }
        $loader->setMethodCalls($out);
        if (!$moved) {
            foreach ($this->fallback($container) as $arguments) {
                $loader->addMethodCall('addPath', $arguments);
            }
        }
    }

    /**
     * @return list<array{string, string}>
     */
    private function fallback(ContainerBuilder $container): array
    {
        $views      = str_replace('%', '%%', dirname(__DIR__, 4) . '/Resources/views');
        $copies     = [];
        $projectDir = $container->hasParameter('kernel.project_dir') ? $container->getParameter('kernel.project_dir') : null;
        if (is_string($projectDir)) {
            $override = $projectDir . '/templates/bundles/' . self::TWIG_NAMESPACE;
            $container->addResource(new FileExistenceResource($override));
            if (is_dir($override)) {
                $copies[] = [str_replace('%', '%%', $override), self::TWIG_NAMESPACE];
            }
        }
        $copies[] = [$views, self::TWIG_NAMESPACE];
        $copies[] = [$views, '!' . self::TWIG_NAMESPACE];

        return $copies;
    }
}
