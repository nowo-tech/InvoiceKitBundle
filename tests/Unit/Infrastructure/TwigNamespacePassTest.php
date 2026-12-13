<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Infrastructure;

use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\TwigNamespacePass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Loader\FilesystemLoader;

use function dirname;
use function sys_get_temp_dir;

/**
 * the new namespace copies the old namespace's paths in order; the fallback when Symfony registered none.
 */
final class TwigNamespacePassTest extends TestCase
{
    private const VIEWS = '/src/Resources/views';

    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/nowo-invoice-kit-twig-pass/100%';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(dirname($this->project));
    }

    public function testWithoutTwigNothingHappens(): void
    {
        $container = new ContainerBuilder();
        (new TwigNamespacePass())->process($container);
        self::assertFalse($container->hasDefinition('twig.loader.native_filesystem'));
    }

    public function testTheOldNamespacePathsAreCopiedInOrder(): void
    {
        $container = new ContainerBuilder();
        $loader    = $container->register('twig.loader.native_filesystem', FilesystemLoader::class);
        $loader->addMethodCall('addPath', ['/host/custom', 'NowoInvoiceKit']);
        $loader->addMethodCall('addPath', ['/host/templates']);
        $loader->addMethodCall('addPath', ['/host/templates/bundles/NowoInvoiceKitBundle', 'NowoInvoiceKit']);
        $loader->addMethodCall('addPath', ['/bundle/views', 'NowoInvoiceKit']);
        $loader->addMethodCall('addPath', ['/bundle/views', '!NowoInvoiceKit']);
        $loader->addMethodCall('addPath', ['/other', 'OtherBundle']);

        (new TwigNamespacePass())->process($container);

        $added = [];
        /** @var list<array{string, list<mixed>}> $calls */
        $calls = $loader->getMethodCalls();
        foreach ($calls as $call) {
            $arguments = $call[1];
            if (($arguments[1] ?? null) === 'NowoInvoiceKitBundle' || ($arguments[1] ?? null) === '!NowoInvoiceKitBundle') {
                $added[] = $arguments;
            }
        }
        self::assertSame([
            ['/host/custom', 'NowoInvoiceKitBundle'],
            ['/host/templates/bundles/NowoInvoiceKitBundle', 'NowoInvoiceKitBundle'],
            ['/bundle/views', 'NowoInvoiceKitBundle'],
            ['/bundle/views', '!NowoInvoiceKitBundle'],
        ], $added);
    }

    public function testTheFallbackRegistersTheViewsBehindAnExistingOverrideAndEscapesPercent(): void
    {
        (new Filesystem())->mkdir($this->project . '/templates/bundles/NowoInvoiceKitBundle');
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $this->project);
        $loader = $container->register('twig.loader.native_filesystem', FilesystemLoader::class);

        (new TwigNamespacePass())->process($container);

        $views = dirname(__DIR__, 3) . self::VIEWS;
        self::assertSame([
            ['addPath', [sys_get_temp_dir() . '/nowo-invoice-kit-twig-pass/100%%/templates/bundles/NowoInvoiceKitBundle', 'NowoInvoiceKitBundle']],
            ['addPath', [$views, 'NowoInvoiceKitBundle']],
            ['addPath', [$views, '!NowoInvoiceKitBundle']],
        ], $loader->getMethodCalls());
    }

    public function testTheFallbackWithoutAProjectDirRegistersTheViewsOnly(): void
    {
        $container = new ContainerBuilder();
        $loader    = $container->register('twig.loader.native_filesystem', FilesystemLoader::class);

        (new TwigNamespacePass())->process($container);

        self::assertCount(2, $loader->getMethodCalls());
    }
}
