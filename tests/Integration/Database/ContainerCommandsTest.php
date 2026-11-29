<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use LogicException;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Model\IdempotencyRecord;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestServices;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\Host;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\TestKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Throwable;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;

/**
 * Container wiring (FR-001: nothing while disabled; build-time refusals; optional collaborators) and the console
 * commands.
 */
final class ContainerCommandsTest extends InvoiceTestCase
{
    public function testDisabledBundleRegistersNothing(): void
    {
        $c = $this->boot(['enabled' => false], null, [], false);
        self::assertFalse($c->has(InvoiceReaderInterface::class));
        self::assertSame('/api/invoicing/v1', $c->getParameter('nowo_invoice_kit.api_path'));
    }

    public function testMissingSecretBoxFailsTheBuild(): void
    {
        $config            = ['enabled' => true] + TestServices::PORTS;
        $config['secrets'] = ['keys' => []];
        $this->expectBuildFailure($config, LogicException::class);
    }

    public function testAnonymousAccessIsRefusedInProd(): void
    {
        $config             = ['enabled' => true] + TestServices::PORTS;
        $config['security'] = ['allow_unauthenticated' => true];
        $this->expectBuildFailure($config, LogicException::class, 'prod');
    }

    public function testReportKitRendererNeedsReportKitServices(): void
    {
        $config              = ['enabled' => true] + TestServices::PORTS;
        $config['documents'] = ['report_kit' => true];
        $this->expectBuildFailure($config, ServiceNotFoundException::class);
    }

    public function testOptionalCollaboratorsWire(): void
    {
        $host = static function (ContainerConfigurator $container, string $url): void {
            Host::standard()($container, $url);
            $container->extension('framework', ['mailer' => ['dsn' => 'null://null']]);
            $container->services()->set('test.limiter', RateLimiterFactory::class)->args([['id' => 'x', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute'], inline_service(InMemoryStorage::class)])->public();
        };
        $c = $this->boot(['mail' => ['sender' => null, 'symfony_mailer' => ['enabled' => true, 'from' => 'kit@example.com']], 'rate_limits' => ['api' => ['limiter' => 'test.limiter'], 'send' => ['limit' => 0]], 'api' => ['enabled' => true]], $host);
        self::assertTrue($c->has(InvoiceReaderInterface::class));
    }

    public function testCommands(): void
    {
        $this->kit(['api' => ['enabled' => true]]);
        $this->issuer();
        $this->st()->failRender = true;
        $id                     = $this->draft();
        $this->issue($id);
        $this->st()->failRender = false;
        $kernel                 = $this->c->get('kernel');
        self::assertInstanceOf(TestKernel::class, $kernel);
        $application = new Application($kernel);

        $render = new CommandTester($application->find('nowo:invoice-kit:documents:render'));
        self::assertSame(2, $render->execute(['--limit' => '0']));
        self::assertSame(2, $render->execute(['--tenant' => ' bad']));
        self::assertSame(0, $render->execute(['--tenant' => 'default']));
        self::assertStringContainsString('Stored 1 document(s).', $render->getDisplay());
        self::assertSame(PdfStatus::Stored, $this->reader()->get($id)->invoice->pdf);

        $store  = $this->inner(InvoiceStoreInterface::class);
        $runner = $this->inner(TransactionRunnerInterface::class);
        $runner->write(static function () use ($store): void {
            $store->add(new IdempotencyRecord('default', 'old', 'draft.create', str_repeat('a', 64), ['status' => 201], new DateTimeImmutable('-3 days')));
            $store->add(new IdempotencyRecord('default', 'new', 'draft.create', str_repeat('a', 64), ['status' => 201], new DateTimeImmutable()));
        });
        $purge = new CommandTester($application->find('nowo:invoice-kit:api:purge-idempotency'));
        self::assertSame(0, $purge->execute([]));
        self::assertStringContainsString('Deleted 1 record(s).', $purge->getDisplay());
        self::assertNull($runner->read(static fn () => $store->idempotency(new TenantRef('default'), 'old', 'draft.create')));
        self::assertNotNull($runner->read(static fn () => $store->idempotency(new TenantRef('default'), 'new', 'draft.create')));
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string<Throwable> $exception
     */
    private function expectBuildFailure(array $config, string $exception, string $env = 'test'): void
    {
        $kernel = new TestKernel('fail' . md5(serialize([$config, $env, $this->name()])), $config, Host::standard(), [], $env);
        try {
            $kernel->boot();
            self::fail('The build must fail.');
        } catch (Throwable $e) {
            self::assertInstanceOf($exception, $e);
        } finally {
            $kernel->shutdown();
        }
    }
}
