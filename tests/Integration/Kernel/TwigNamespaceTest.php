<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Kernel;

use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\TwigNamespacePass;
use Psr\Container\ContainerInterface;
use Twig\Environment;

use function dirname;
use function realpath;

/**
 * REQ-TWIG-002 (0.2.0): `@NowoInvoiceKitBundle` is the namespace; the deprecated `@NowoInvoiceKit` resolves to the same
 * files, and `@!` reaches the original through either name.
 */
final class TwigNamespaceTest extends KernelTestCase
{
    private const TEMPLATE = 'pdf/invoice.html.twig';

    public function testBothNamespacesResolveToTheBundleViews(): void
    {
        $container = $this->boot(schema: false);
        $tests     = $container->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $tests);
        $twig = $tests->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $original = realpath(dirname(__DIR__, 3) . '/src/Resources/views/' . self::TEMPLATE);

        foreach (['@' . TwigNamespacePass::TWIG_NAMESPACE . '/', '@' . TwigNamespacePass::LEGACY_NAMESPACE . '/', '@!NowoInvoiceKitBundle/', '@!NowoInvoiceKit/'] as $prefix) {
            self::assertSame($original, realpath($twig->getLoader()->getSourceContext($prefix . self::TEMPLATE)->getPath()), $prefix);
        }
    }
}
