<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Infrastructure;

use Nowo\InvoiceKitBundle\NowoInvoiceKitBundle;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

final class BundlePrependTest extends TestCase
{
    public function testWithoutDoctrineNothingIsPrepended(): void
    {
        $builder = new ContainerBuilder();
        $builder->prependExtensionConfig('nowo_invoice_kit', ['enabled' => true, 'doctrine' => ['entity_manager' => null]]);
        $instanceof   = [];
        $configurator = new ContainerConfigurator($builder, new PhpFileLoader($builder, new FileLocator()), $instanceof, __FILE__, __FILE__);
        (new ReflectionMethod(NowoInvoiceKitBundle::class, 'prependExtension'))->invoke(new NowoInvoiceKitBundle(), $configurator, $builder);
        self::assertSame([], $builder->getExtensionConfig('doctrine'));
    }
}
