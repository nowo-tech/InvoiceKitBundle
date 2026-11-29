<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Api;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Api\ApiCaller;
use Nowo\InvoiceKitBundle\Api\InvoiceApiCall;
use Nowo\InvoiceKitBundle\Api\InvoiceApiGrant;
use Nowo\InvoiceKitBundle\Api\InvoiceApiLevel;
use Nowo\InvoiceKitBundle\Api\InvoiceApiOperation;
use Nowo\InvoiceKitBundle\Api\InvoiceApiPrincipal;
use Nowo\InvoiceKitBundle\Api\InvoiceApiReach;
use Nowo\InvoiceKitBundle\Api\InvoiceApiResult;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Model\IdempotencyRecord;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceActorResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api\InvoiceApiRouteLoader;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api\SecurityUserInvoiceApiAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

use function in_array;

/**
 * The per-call caller, the default authenticator and the route loader.
 */
final class ApiEdgeTest extends TestCase
{
    public function testCallerStoresTheOutcomeOnce(): void
    {
        $access = $this->access(['view', 'amounts_view']);
        $store  = $this->createMock(InvoiceStoreInterface::class);
        $added  = [];
        $store->method('add')->willReturnCallback(static function (object $row) use (&$added): void {
            $added[] = $row;
        });
        $call   = new InvoiceApiCall(InvoiceApiOperation::DraftDelete, new InvoiceApiPrincipal(new ActorRef('bob'), new InvoiceApiGrant(InvoiceApiLevel::Issue, true, true), InvoiceApiReach::everything(), 't1', 'Token', InvoiceApiPrincipal::MCP), new TenantRef('acme'), [], [], 'key-1', 3);
        $caller = new ApiCaller($call, $access, $store, new DateTimeImmutable(), 'hash', static fn (mixed $r): ?InvoiceApiResult => $r === 'skip' ? null : InvoiceApiResult::ok(['ok' => true]));
        self::assertSame('acme', $caller->tenant()->value);
        self::assertSame('bob', $caller->actor()->value);
        self::assertTrue($caller->isGranted(InvoicePermission::View, new TenantRef('acme'), new ActorRef('bob')));
        self::assertFalse($caller->isGranted(InvoicePermission::Issue, new TenantRef('acme'), new ActorRef('bob')));
        self::assertSame('mcp', $caller->origin()->channel);
        self::assertSame('t1', $caller->origin()->tokenId);
        $caller->beginUnit();
        $caller->endUnit('skip');
        $caller->endUnit(null);
        $caller->endUnit(null);
        self::assertCount(1, $added);
        self::assertInstanceOf(IdempotencyRecord::class, $added[0]);
        $caller->beginUnit();
        $caller->endUnit(null);
        self::assertCount(2, $added);
        (new ApiCaller($call, $access, $store, new DateTimeImmutable()))->endUnit(null);
        self::assertCount(2, $added);
    }

    public function testAuthenticator(): void
    {
        $actors  = $this->createMock(InvoiceActorResolverInterface::class);
        $tenants = $this->createMock(InvoiceTenantResolverInterface::class);
        $actors->method('current')->willReturnOnConsecutiveCalls(null, new ActorRef('a'), new ActorRef('a'), new ActorRef('a'), new ActorRef('a'), new ActorRef('a'));
        $tenants->method('current')->willReturn(new TenantRef('t'));
        $request = new Request();
        self::assertNull((new SecurityUserInvoiceApiAuthenticator($actors, $tenants, $this->access([])))->authenticate($request));
        self::assertNull((new SecurityUserInvoiceApiAuthenticator($actors, $tenants, $this->access([])))->authenticate($request));
        $view = (new SecurityUserInvoiceApiAuthenticator($actors, $tenants, $this->access(['view'])))->authenticate($request);
        self::assertSame(InvoiceApiLevel::View, $view?->grant->level);
        self::assertFalse($view->grant->amounts);
        $issue = (new SecurityUserInvoiceApiAuthenticator($actors, $tenants, $this->access(['view', 'issue', 'amounts_view'])))->authenticate($request);
        self::assertSame(InvoiceApiLevel::Issue, $issue?->grant->level);
        self::assertTrue($issue->grant->fiscal && $issue->grant->destructive && $issue->grant->amounts);
        $manage = (new SecurityUserInvoiceApiAuthenticator($actors, $tenants, $this->access(['manage'])))->authenticate($request);
        self::assertSame(InvoiceApiLevel::Manage, $manage?->grant->level);
        self::assertTrue($manage->reach->allows(new TenantRef('x')));
        $noTenant = $this->createMock(InvoiceTenantResolverInterface::class);
        $noTenant->method('current')->willReturn(null);
        self::assertNull((new SecurityUserInvoiceApiAuthenticator($actors, $noTenant, $this->access(['view'])))->authenticate($request));
    }

    public function testRouteLoader(): void
    {
        $loader = new InvoiceApiRouteLoader('/api/invoicing/v1');
        self::assertTrue($loader->supports('.', 'nowo_invoice_kit_api'));
        self::assertFalse($loader->supports('.', 'other'));
        $routes = $loader->load('.');
        self::assertCount(11, $routes);
        $route = $routes->get('nowo_invoice_kit_api_invoice_issue');
        self::assertNotNull($route);
        self::assertSame('/api/invoicing/v1/invoices/{id}/issue', $route->getPath());
        self::assertSame(['POST'], $route->getMethods());
    }

    /**
     * @param list<string> $granted
     */
    private function access(array $granted): InvoiceAccessCheckerInterface
    {
        return new class($granted) implements InvoiceAccessCheckerInterface {
            /**
             * @param list<string> $granted
             */
            public function __construct(private readonly array $granted)
            {
            }

            public function isGranted(InvoicePermission $permission, TenantRef $tenant, ActorRef $actor): bool
            {
                return in_array($permission->value, $this->granted, true);
            }
        };
    }
}
