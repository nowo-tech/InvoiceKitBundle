<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Nowo\InvoiceKitBundle\Api\InvoiceApiCall;
use Nowo\InvoiceKitBundle\Api\InvoiceApiGrant;
use Nowo\InvoiceKitBundle\Api\InvoiceApiLevel;
use Nowo\InvoiceKitBundle\Api\InvoiceApiOperation;
use Nowo\InvoiceKitBundle\Api\InvoiceApiOperationsInterface;
use Nowo\InvoiceKitBundle\Api\InvoiceApiPrincipal;
use Nowo\InvoiceKitBundle\Api\InvoiceApiReach;
use Nowo\InvoiceKitBundle\Api\InvoiceApiResult;
use Nowo\InvoiceKitBundle\Domain\Model\IdempotencyRecord;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestSeriesProvider;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\Host;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitRetryEvent;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function is_array;
use function json_decode;
use function ksort;
use function str_starts_with;

/**
 * Two API sends with the same `Idempotency-Key` on two kernels, so two database connections (REQ-RUNTIME-003, audit
 * ZEV-v-L1 / ZEV-v-I3): the customer gets one mail whatever the interleaving.
 *
 * - Replayed claim: call A's claim unit fails at its flush with a retryable error and is rolled back; before A's
 *   replay, call B (the other connection) claims, mails and records; A's replay finds B's row, which carries another
 *   nonce, and answers B's stored outcome without mailing.
 * - Claim collision: call B passed the pre-check, and while its claim unit runs call A's claim (the other connection)
 *   commits; B's insert collides on the key and B answers 409 `CONFLICT_001` + `Retry-After` without mailing.
 */
final class SendClaimRaceTest extends InvoiceTestCase
{
    private const CONFIG = ['series' => ['provider' => TestSeriesProvider::class], 'api' => ['enabled' => true]];

    public function testReplayedClaimUnitDoesNotAdoptAnotherCallsClaim(): void
    {
        [$a, $b, $send] = $this->twoCalls();
        // A's first claim flush fails with a lock wait timeout (a retryable error): the unit is rolled back and replayed.
        $failed = new class {
            public bool $done = false;

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if (!$this->done && $entity instanceof IdempotencyRecord && $entity->isPending()) {
                        $this->done = true;

                        throw new LockWaitTimeoutException(new class('Lock wait timeout exceeded', 'HY000', 1205) extends AbstractException {}, null);
                    }
                }
            }
        };
        $this->manager($a)->getEventManager()->addEventListener(Events::onFlush, $failed);
        // Between A's rollback and A's replay, B sends with the same key on its own connection.
        $second     = null;
        $dispatcher = $this->inner(EventDispatcherInterface::class);
        $dispatcher->addListener(WriteUnitRetryEvent::class, function () use ($b, $send, &$second): void {
            $second ??= $this->service($b, InvoiceApiOperationsInterface::class)->run($send);
        });

        $first = $this->service($a, InvoiceApiOperationsInterface::class)->run($send);

        self::assertTrue($failed->done);
        self::assertInstanceOf(InvoiceApiResult::class, $second);
        self::assertSame(200, $second->status);
        self::assertSame(200, $first->status);
        self::assertSame('true', $first->headers['Idempotent-Replayed'] ?? null);
        self::assertSame($this->number($second), $this->number($first));
        // One mail (sent by B), one delivery row.
        self::assertCount(0, $this->state($a)->mails);
        self::assertCount(1, $this->state($b)->mails);
        self::assertEquals(1, $this->manager($a)->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_invoice_delivery'));
    }

    public function testClaimCollisionAnswersConflictWithoutMail(): void
    {
        if (str_starts_with(TestKernel::defaultDatabaseUrl(), 'sqlite')) {
            self::markTestSkipped('SQLite serialises writers: another connection cannot commit a claim while the unit runs.');
        }
        [$a, $b, $send] = $this->twoCalls();
        // While B's claim unit flushes (B passed the pre-check), A commits its claim of the key on the other connection.
        $other = $this->manager($a);
        $race  = new class($other) {
            public bool $done = false;

            public function __construct(private readonly EntityManagerInterface $other)
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if (!$this->done && $entity instanceof IdempotencyRecord && $entity->isPending()) {
                        $this->done = true;
                        $this->other->persist(new IdempotencyRecord($entity->getTenantId(), $entity->getIdemKey(), $entity->getOperation(), $entity->getRequestHash(), ['pending' => true, 'claim' => 'call-a'], $entity->getCreatedAt()));
                        $this->other->flush();
                        $this->other->clear();
                    }
                }
            }
        };
        $this->manager($b)->getEventManager()->addEventListener(Events::onFlush, $race);

        $result = $this->service($b, InvoiceApiOperationsInterface::class)->run($send);

        self::assertTrue($race->done);
        self::assertSame(409, $result->status);
        self::assertSame('CONFLICT_001', $this->code($result));
        self::assertArrayHasKey('Retry-After', $result->headers);
        self::assertCount(0, $this->state($b)->mails);
        // A's claim is kept (B never releases a claim it does not own).
        $stored = $other->getConnection()->fetchOne('SELECT response FROM nowo_invoice_idempotency');
        self::assertIsString($stored);
        self::assertSame(['claim' => 'call-a', 'pending' => true], $this->sorted(json_decode($stored, true)));
    }

    public function testFailedReleaseKeepsTheUnavailableAnswer(): void
    {
        [$a, , $send] = $this->twoCalls();
        // The hand-over fails and so does the release of the claim: the call still answers INV_009, and the claim stays
        // pending (the same key answers CONFLICT_001 until the purge, never a second mail).
        $this->state($a)->failMail = true;
        $broken                    = new class {
            public bool $done = false;

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityDeletions() as $entity) {
                    if ($entity instanceof IdempotencyRecord) {
                        $this->done = true;

                        throw new RuntimeException('The database is gone.');
                    }
                }
            }
        };
        $this->manager($a)->getEventManager()->addEventListener(Events::onFlush, $broken);
        $ops = $this->service($a, InvoiceApiOperationsInterface::class);

        $result = $ops->run($send);

        self::assertTrue($broken->done);
        self::assertSame(503, $result->status);
        self::assertSame('INV_009', $this->code($result));
        $this->state($a)->failMail = false;
        $retry                     = $ops->run($send);
        self::assertSame(409, $retry->status);
        self::assertSame('CONFLICT_001', $this->code($retry));
        self::assertCount(0, $this->state($a)->mails);
    }

    /**
     * Kernel A (with the issued invoice), kernel B on its own connection, and the send call both make.
     *
     * @return array{ContainerInterface, ContainerInterface, InvoiceApiCall}
     */
    private function twoCalls(): array
    {
        $a       = $this->boot(self::CONFIG, Host::standard());
        $this->c = $a;
        $this->issuer();
        $id = $this->draft();
        $this->issue($id);
        $b         = $this->boot(self::CONFIG, Host::standard(), [], false);
        $principal = new InvoiceApiPrincipal(new ActorRef('alice'), new InvoiceApiGrant(InvoiceApiLevel::Issue, true, true, true), InvoiceApiReach::everything());

        return [$a, $b, new InvoiceApiCall(InvoiceApiOperation::InvoiceSend, $principal, TenantRef::default(), ['id' => $id], ['recipients' => ['buyer@example.com']], 'send-1')];
    }

    private function manager(ContainerInterface $container): EntityManagerInterface
    {
        $em = $container->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function number(InvoiceApiResult $result): mixed
    {
        return is_array($result->body['data'] ?? null) ? $result->body['data']['number'] ?? null : null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function sorted(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        ksort($value);

        return $value;
    }

    private function code(InvoiceApiResult $result): mixed
    {
        return is_array($result->body['error'] ?? null) ? $result->body['error']['code'] ?? null : null;
    }
}
