<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Kernel;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestServices;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

use function array_replace_recursive;
use function assert;
use function count;
use function hash;
use function serialize;

/**
 * Boots a {@see TestKernel} per test (its container cached by configuration in the process) and recreates the kit's
 * schema.
 */
abstract class KernelTestCase extends TestCase
{
    /** @var list<TestKernel> */
    private array $kernels = [];

    protected function tearDown(): void
    {
        foreach ($this->kernels as $kernel) {
            $kernel->shutdown();
        }
        $this->kernels = [];
    }

    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(TestKernel::baseDir());
    }

    /**
     * Boots a kernel with every test double wired (`$config` merged over it) and a fresh schema.
     *
     * @param array<string, mixed> $config
     * @param list<string> $routes
     */
    protected function boot(array $config = [], ?Closure $host = null, array $routes = [], bool $schema = true): ContainerInterface
    {
        /** @var array<string, mixed> $full */
        $full   = array_replace_recursive(['enabled' => true] + TestServices::PORTS, $config);
        $id     = 'k' . hash('xxh128', serialize([$full, $routes, $host instanceof Closure ? count($this->kernels) . static::class . $this->name() . $this->dataName() : 'standard']));
        $kernel = new TestKernel($id, $full, $host ?? Host::standard(), $routes);
        $kernel->boot();
        $this->kernels[] = $kernel;
        $container       = $kernel->getContainer();
        if ($schema) {
            $this->schema($container);
        }

        return $container;
    }

    /**
     * Drops and creates the kit's tables.
     */
    protected function schema(ContainerInterface $container): void
    {
        $em = $container->get('nowo_invoice_kit.entity_manager');
        assert($em instanceof EntityManagerInterface);
        $tool     = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
    }

    /**
     * The test doubles' state.
     */
    protected function state(ContainerInterface $container): TestState
    {
        $state = $container->get(TestState::class);
        assert($state instanceof TestState);

        return $state;
    }

    /**
     * A public service of the container.
     *
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    protected function service(ContainerInterface $container, string $id): object
    {
        $service = $container->get($id);
        assert($service instanceof $id);

        return $service;
    }
}
