<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Api;

use Nowo\InvoiceKitBundle\Api\InvoiceApiCall;
use Nowo\InvoiceKitBundle\Api\InvoiceApiGrant;
use Nowo\InvoiceKitBundle\Api\InvoiceApiLevel;
use Nowo\InvoiceKitBundle\Api\InvoiceApiOperation;
use Nowo\InvoiceKitBundle\Api\InvoiceApiOperations;
use Nowo\InvoiceKitBundle\Api\InvoiceApiOperationsInterface;
use Nowo\InvoiceKitBundle\Api\InvoiceApiPrincipal;
use Nowo\InvoiceKitBundle\Api\InvoiceApiReach;
use Nowo\InvoiceKitBundle\Api\InvoiceApiResult;
use Nowo\InvoiceKitBundle\Application\DeliveryService;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftService;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerService;
use Nowo\InvoiceKitBundle\Application\InvoiceReader;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceRateLimiterInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceFeatureGateInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Throwable;

/**
 * The operations layer in process (the agent channel): checks, idempotency and the answer of every refusal.
 */
final class ApiOperationsTest extends ApiTestCase
{
    public function testAgentChannelAndChecks(): void
    {
        $c   = $this->api(['api' => ['http' => ['enabled' => false]]]);
        $ops = $this->service($c, InvoiceApiOperationsInterface::class);
        $this->issuer($c);
        $full = new InvoiceApiGrant(InvoiceApiLevel::Manage, true, true, true);
        $mcp  = new InvoiceApiPrincipal(new ActorRef('agent'), $full, InvoiceApiReach::everything(), 'tok', 'Agent', InvoiceApiPrincipal::MCP);
        $t    = TenantRef::default();

        $created = $ops->run(new InvoiceApiCall(InvoiceApiOperation::DraftCreate, $mcp, $t, [], self::draftBody(), 'c1'));
        self::assertSame(201, $created->status);
        $data = self::dig($created->body, 'data');
        self::assertIsArray($data);
        $id = self::str(self::dig($data, 'id'));
        self::assertSame(403, $ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceIssue, $mcp, $t, ['id' => $id], [], 'i1', 1))->status);
        self::assertSame(404, $ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoicesList, new InvoiceApiPrincipal(new ActorRef('a'), $full, InvoiceApiReach::limitedTo(['other'])), $t))->status);
        self::assertSame(412, $ops->run(new InvoiceApiCall(InvoiceApiOperation::DraftDelete, $mcp, $t, ['id' => $id]))->status);
        self::assertSame(422, $ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceGet, $mcp, $t))->status);

        $state                  = $this->state($c);
        $state->grants['issue'] = false;
        $denied                 = $ops->run(new InvoiceApiCall(InvoiceApiOperation::DraftCreate, $mcp, $t, [], [], 'c2'));
        self::assertSame(404, $denied->status);
        self::assertSame('ACCESS_002', self::dig($denied->body, 'error', 'code'));
    }

    public function testFiscalToolsAndPdfMetadata(): void
    {
        $c   = $this->api(['api' => ['mcp' => ['allow_fiscal' => true]], 'security' => ['deny_status' => 403]]);
        $ops = $this->service($c, InvoiceApiOperations::class);
        $this->issuer($c);
        $mcp    = new InvoiceApiPrincipal(new ActorRef('agent'), new InvoiceApiGrant(InvoiceApiLevel::Issue, true, true, true), InvoiceApiReach::everything(), 'tok', null, InvoiceApiPrincipal::MCP);
        $t      = TenantRef::default();
        $id     = self::str(self::dig($ops->run(new InvoiceApiCall(InvoiceApiOperation::DraftCreate, $mcp, $t, [], self::draftBody(), 'c1'))->body, 'data', 'id'));
        $get    = $ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceGet, $mcp, $t, ['id' => $id]));
        $issued = $ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceIssue, $mcp, $t, ['id' => $id], ['confirm_over_invoicing' => false], 'i1', self::int(self::dig($get->body, 'data', 'version'))));
        self::assertSame(200, $issued->status);
        $pdf = $ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoicePdf, $mcp, $t, ['id' => $id]));
        self::assertSame('F2026-00001', self::dig($pdf->body, 'data', 'number'));
        self::assertIsInt(self::dig($pdf->body, 'data', 'bytes'));
        $this->state($c)->grants['view'] = false;
        self::assertSame(403, $ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceGet, $mcp, $t, ['id' => $id]))->status);
    }

    public function testConcurrentSendsWithTheSameKeyMailOnce(): void
    {
        $c   = $this->api(['api' => ['http' => ['enabled' => false]]]);
        $ops = $this->service($c, InvoiceApiOperationsInterface::class);
        $this->issuer($c);
        $p       = new InvoiceApiPrincipal(new ActorRef('a'), new InvoiceApiGrant(InvoiceApiLevel::Issue, true, true, true), InvoiceApiReach::everything());
        $t       = TenantRef::default();
        $id      = self::str(self::dig($ops->run(new InvoiceApiCall(InvoiceApiOperation::DraftCreate, $p, $t, [], self::draftBody(), 'c1'))->body, 'data', 'id'));
        $version = self::int(self::dig($ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceGet, $p, $t, ['id' => $id]))->body, 'data', 'version'));
        self::assertSame(200, $ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceIssue, $p, $t, ['id' => $id], [], 'i1', $version))->status);
        $state = $this->state($c);
        $send  = new InvoiceApiCall(InvoiceApiOperation::InvoiceSend, $p, $t, ['id' => $id], ['recipients' => ['buyer@example.com']], 's1');

        // A hand-over that fails frees the key: the same request can be sent again.
        $state->failMail = true;
        self::assertSame('INV_009', self::dig($ops->run($send)->body, 'error', 'code'));
        $state->failMail = false;

        // While the first call's mail is leaving, a second call with the same key is refused on the claimed key.
        $second        = null;
        $state->onMail = static function () use ($ops, $send, &$second): void {
            $second = $ops->run($send);
        };
        $first = $ops->run($send);
        self::assertSame(200, $first->status);
        self::assertInstanceOf(InvoiceApiResult::class, $second);
        self::assertSame(409, $second->status);
        self::assertSame('CONFLICT_001', self::dig($second->body, 'error', 'code'));
        self::assertArrayHasKey('Retry-After', $second->headers);
        self::assertCount(1, $state->mails);
        // Once recorded, the key replays the outcome without mailing again.
        $replay = $ops->run($send);
        self::assertSame(200, $replay->status);
        self::assertSame('true', $replay->headers['Idempotent-Replayed'] ?? null);
        self::assertSame(self::dig($first->body, 'data', 'number'), self::dig($replay->body, 'data', 'number'));
        self::assertCount(1, $state->mails);
    }

    public function testAFailedReleaseIsLoggedAndKeepsTheUnavailableAnswer(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('could not be released'), ['exception' => RuntimeException::class, 'operation' => InvoiceApiOperation::InvoiceSend->value]);
        $this->failedRelease($logger);
    }

    public function testWithoutALoggerAFailedReleaseStillAnswersUnavailable(): void
    {
        // Audit ZFA-I3: a missing `logger` service passes null (`nullOnInvalid()`): the operations fall back to a null logger.
        $this->failedRelease(null);
    }

    private function failedRelease(?LoggerInterface $logger): void
    {
        // Audit ZEX-I4: the claim of the key stays pending when its release fails; the operator is told (exception class
        // and operation only: no key, no recipient, no message), and the call still answers INV_009.
        $c = $this->api(['api' => ['http' => ['enabled' => false]]]);
        $this->issuer($c);
        $good    = $this->service($c, InvoiceApiOperations::class);
        $p       = new InvoiceApiPrincipal(new ActorRef('a'), new InvoiceApiGrant(InvoiceApiLevel::Issue, true, true, true), InvoiceApiReach::everything());
        $t       = TenantRef::default();
        $id      = self::str(self::dig($good->run(new InvoiceApiCall(InvoiceApiOperation::DraftCreate, $p, $t, [], self::draftBody(), 'c1'))->body, 'data', 'id'));
        $version = self::int(self::dig($good->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceGet, $p, $t, ['id' => $id]))->body, 'data', 'version'));
        self::assertSame(200, $good->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceIssue, $p, $t, ['id' => $id], [], 'i1', $version))->status);
        $this->state($c)->failMail = true;

        $test = $c->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $test);
        $inner = $test->get(TransactionRunnerInterface::class);
        $store = $test->get(InvoiceStoreInterface::class);
        $clock = $c->get('clock');
        self::assertInstanceOf(TransactionRunnerInterface::class, $inner);
        self::assertInstanceOf(InvoiceStoreInterface::class, $store);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $runner = new class($inner) implements TransactionRunnerInterface {
            public function __construct(private readonly TransactionRunnerInterface $inner)
            {
            }

            public function write(callable $work): mixed
            {
                throw new RuntimeException('The database is gone (buyer@example.com).');
            }

            public function read(callable $work): mixed
            {
                return $this->inner->read($work);
            }
        };
        $limiter = new class implements InvoiceRateLimiterInterface {
            public function consume(string $bucket, string $key): void
            {
            }
        };
        $ops = new InvoiceApiOperations(
            $this->service($c, InvoiceDraftService::class),
            $this->service($c, InvoiceIssuerService::class),
            $this->service($c, DeliveryService::class),
            $this->service($c, InvoiceReader::class),
            $this->service($c, InvoiceAccessCheckerInterface::class),
            $this->service($c, InvoiceFeatureGateInterface::class),
            $store,
            $runner,
            $limiter,
            $clock,
            logger: $logger,
        );
        $send = new InvoiceApiCall(InvoiceApiOperation::InvoiceSend, $p, $t, ['id' => $id], ['recipients' => ['buyer@example.com']], 's1');

        self::assertSame('INV_009', self::dig($ops->run($send)->body, 'error', 'code'));
    }

    public function testRealRefusals(): void
    {
        $c   = $this->api(['mail' => ['sender' => null], 'rate_limits' => ['api' => ['limit' => 3]]]);
        $ops = $this->service($c, InvoiceApiOperations::class);
        $p   = new InvoiceApiPrincipal(new ActorRef('a'), new InvoiceApiGrant(InvoiceApiLevel::Issue, true, true, true), InvoiceApiReach::everything());
        $t   = TenantRef::default();
        self::assertSame('INV_003', self::dig($ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceIssue, $p, $t, ['id' => '00000000-0000-7000-8000-000000000000'], [], 'x', 1))->body, 'error', 'code'));
        self::assertSame('INV_009', self::dig($ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoiceSend, $p, $t, ['id' => 'x'], ['recipients' => ['a@example.com']], 's'))->body, 'error', 'code'));
        self::assertSame('INV_004', self::dig($ops->run(new InvoiceApiCall(InvoiceApiOperation::DraftCreate, $p, $t, [], ['series_key' => 'nope'], 'c'))->body, 'error', 'code'));
        $limited = $ops->run(new InvoiceApiCall(InvoiceApiOperation::InvoicesList, $p, $t));
        self::assertSame(429, $limited->status);
        self::assertArrayHasKey('Retry-After', $limited->headers);
    }

    /**
     * Every domain refusal and lock conflict becomes its code (raised here by the rate limiter, the first collaborator).
     */
    public function testExceptionMapping(): void
    {
        $c     = $this->api(['api' => ['http' => ['enabled' => false]]]);
        $cases = [
            [new NotAvailableException(), 404, 'ACCESS_001', []],
            [new AccessDeniedException(), 404, 'ACCESS_002', []],
            [InvalidInputException::field('x', 'error.x'), 422, 'INPUT_001', []],
            [new IssuerIncompleteException(['rate']), 422, 'INV_003', []],
            [new ConflictException(ConflictException::PDF_NOT_READY, 2), 409, 'INV_011', ['Retry-After' => '2']],
            [new ConflictException(ConflictException::NUMBER_TAKEN, null, null, ['reason' => 'series_overlap']), 409, 'INV_005', []],
            [new InvoiceLockedException(), 409, 'INV_002', []],
            [new UnavailableException(), 503, 'INV_009', []],
            [new RateLimitedException('api', 7), 429, 'RATE_001', ['Retry-After' => '7']],
            [new ConcurrencyConflict(3, TransientFailureKind::Deadlock, 5, new RuntimeException('x')), 409, 'CONFLICT_001', ['Retry-After' => '5', 'X-Conflict-Code' => 'CONFLICT_001']],
            [new ConcurrencyConflict(3, TransientFailureKind::Deadlock, null, new RuntimeException('x')), 409, 'CONFLICT_001', ['Retry-After' => '2']],
            [new ConcurrencyConflict(1, TransientFailureKind::Deadlock, null, new RuntimeException('x'), true), 409, 'CONFLICT_002', ['X-Conflict-Code' => 'CONFLICT_002']],
            [new DocumentTamperedException(), 500, 'INV_500', []],
            [new DuplicateRowException(new RuntimeException('x')), 409, 'CONFLICT_001', []],
        ];
        $p = new InvoiceApiPrincipal(new ActorRef('a'), new InvoiceApiGrant(InvoiceApiLevel::Issue, true), InvoiceApiReach::everything());
        foreach ($cases as [$exception, $status, $code, $headers]) {
            $result = $this->operations($c, $exception)->run(new InvoiceApiCall(InvoiceApiOperation::InvoicesList, $p, TenantRef::default()));
            self::assertSame($status, $result->status, $code);
            self::assertSame($code, self::dig($result->body, 'error', 'code'));
            foreach ($headers as $name => $value) {
                self::assertSame($value, $result->headers[$name] ?? null, $name);
            }
        }
        $ops      = $this->service($c, InvoiceApiOperations::class);
        $create   = new InvoiceApiCall(InvoiceApiOperation::DraftCreate, $p, TenantRef::default(), [], [], 'dup');
        $original = $ops->run($create);
        $replay   = $this->operations($c, new DuplicateRowException(new RuntimeException('x')))->run($create);
        self::assertSame($original->body, $replay->body);
    }

    private function operations(ContainerInterface $c, Throwable $failure): InvoiceApiOperations
    {
        $test = $c->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $test);
        $limiter = new class($failure) implements InvoiceRateLimiterInterface {
            public function __construct(private readonly Throwable $failure)
            {
            }

            public function consume(string $bucket, string $key): void
            {
                throw $this->failure;
            }
        };
        $store  = $test->get(InvoiceStoreInterface::class);
        $runner = $test->get(TransactionRunnerInterface::class);
        $clock  = $c->get('clock');
        self::assertInstanceOf(InvoiceStoreInterface::class, $store);
        self::assertInstanceOf(TransactionRunnerInterface::class, $runner);
        self::assertInstanceOf(ClockInterface::class, $clock);

        return new InvoiceApiOperations(
            $this->service($c, InvoiceDraftService::class),
            $this->service($c, InvoiceIssuerService::class),
            $this->service($c, DeliveryService::class),
            $this->service($c, InvoiceReader::class),
            $this->service($c, InvoiceAccessCheckerInterface::class),
            $this->service($c, InvoiceFeatureGateInterface::class),
            $store,
            $runner,
            $limiter,
            $clock,
        );
    }
}
