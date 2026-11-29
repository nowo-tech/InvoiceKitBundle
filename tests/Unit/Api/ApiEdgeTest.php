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
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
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

    public function testReplayedClaimUnitTakesOnlyItsOwnClaim(): void
    {
        // ZEV-v-L1: the send's claim unit, rolled back and replayed, claims again when the key has no row, takes the row
        // as its own only with its nonce, and refuses another call's claim before the mail.
        $store   = $this->createMock(InvoiceStoreInterface::class);
        $added   = [];
        $current = null;
        $store->method('add')->willReturnCallback(static function (object $row) use (&$added): void {
            $added[] = $row;
        });
        $store->method('idempotency')->willReturnCallback(static function () use (&$current): ?IdempotencyRecord {
            return $current;
        });
        $call    = new InvoiceApiCall(InvoiceApiOperation::InvoiceSend, new InvoiceApiPrincipal(new ActorRef('bob'), new InvoiceApiGrant(InvoiceApiLevel::Issue, true, true), InvoiceApiReach::everything()), new TenantRef('acme'), ['id' => 'x'], [], 'key-1');
        $respond = static fn (mixed $r): ?InvoiceApiResult => $r === null ? InvoiceApiResult::ok(['sent' => true]) : null;
        $caller  = new ApiCaller($call, $this->access([]), $store, new DateTimeImmutable(), 'hash', $respond, 'nonce-a');
        $caller->beginUnit();
        $caller->endUnit('mail');
        self::assertCount(1, $added);
        $claim = $added[0];
        self::assertInstanceOf(IdempotencyRecord::class, $claim);
        self::assertTrue($claim->isClaimedBy('nonce-a'));
        self::assertFalse($claim->isClaimedBy('nonce-b'));
        // Rolled back (no row): the replay claims again.
        $caller->beginUnit();
        $caller->endUnit('mail');
        self::assertCount(2, $added);
        $again = $added[1];
        self::assertInstanceOf(IdempotencyRecord::class, $again);
        // Committed (our row): the record unit completes it, nothing is added.
        $current = $again;
        $caller->beginUnit();
        $caller->endUnit(null);
        self::assertCount(2, $added);
        self::assertFalse($again->isPending());
        self::assertFalse($again->isClaimedBy('nonce-a'));
        $body = $again->getResponse()['body'] ?? null;
        self::assertIsArray($body);
        self::assertSame(['sent' => true], $body['data'] ?? null);
        // Rolled back while another call claimed the key: refused before the mail.
        $other = new ApiCaller($call, $this->access([]), $store, new DateTimeImmutable(), 'hash', $respond, 'nonce-b');
        $other->beginUnit();
        $other->endUnit('mail');
        self::assertCount(3, $added);
        $current = new IdempotencyRecord('acme', 'key-1', 'invoice.send', 'hash', ['pending' => true, 'claim' => 'nonce-c'], new DateTimeImmutable());
        $this->expectException(DuplicateRowException::class);
        $other->beginUnit();
    }

    public function testAuthenticator(): void
    {
        $actors  = $this->createMock(InvoiceActorResolverInterface::class);
        $tenants = $this->createMock(InvoiceTenantResolverInterface::class);
        $actors->method('current')->willReturnOnConsecutiveCalls(new ActorRef('a'), null, new ActorRef('a'));
        $tenants->method('current')->willReturn(new TenantRef('t'));
        $request = new Request();
        // A session has no token: the full grant, so the person's permissions decide (deny_status, never TOKEN_001).
        $person = (new SecurityUserInvoiceApiAuthenticator($actors, $tenants))->authenticate($request);
        self::assertNotNull($person);
        self::assertSame(InvoiceApiLevel::Manage, $person->grant->level);
        self::assertTrue($person->grant->amounts && $person->grant->fiscal && $person->grant->destructive);
        self::assertTrue($person->reach->allows(new TenantRef('x')));
        self::assertNull((new SecurityUserInvoiceApiAuthenticator($actors, $tenants))->authenticate(new Request()));
        $noTenant = $this->createMock(InvoiceTenantResolverInterface::class);
        $noTenant->method('current')->willReturn(null);
        self::assertNull((new SecurityUserInvoiceApiAuthenticator($actors, $noTenant))->authenticate($request));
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
