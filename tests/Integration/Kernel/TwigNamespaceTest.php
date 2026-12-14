<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Kernel;

use Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\TwigNamespacePass;
use Psr\Container\ContainerInterface;
use Twig\Environment;

use function dirname;
use function realpath;

/**
 * REQ-TWIG-002: `@NowoInvoiceKitBundle` is the namespace and `@!` reaches the original; the `@NowoInvoiceKit` alias
 * deprecated in 0.2.0 is gone in 0.3.0.
 */
final class TwigNamespaceTest extends KernelTestCase
{
    private const TEMPLATE = 'pdf/invoice.html.twig';

    public function testTheBundleNamespaceResolvesAndTheOldAliasIsGone(): void
    {
        $container = $this->boot(schema: false);
        $tests     = $container->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $tests);
        $twig = $tests->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $original = realpath(dirname(__DIR__, 3) . '/src/Resources/views/' . self::TEMPLATE);

        foreach (['@' . TwigNamespacePass::TWIG_NAMESPACE . '/', '@!NowoInvoiceKitBundle/'] as $prefix) {
            self::assertSame($original, realpath($twig->getLoader()->getSourceContext($prefix . self::TEMPLATE)->getPath()), $prefix);
        }
        foreach (['@' . TwigNamespacePass::LEGACY_NAMESPACE . '/', '@!NowoInvoiceKit/'] as $prefix) {
            self::assertFalse($twig->getLoader()->exists($prefix . self::TEMPLATE), $prefix);
        }
    }
}
