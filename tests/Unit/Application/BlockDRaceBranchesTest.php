<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Input\PaymentInput;
use Nowo\InvoiceKitBundle\Application\InvoiceAccess;
use Nowo\InvoiceKitBundle\Application\InvoicePaymentService;
use Nowo\InvoiceKitBundle\Application\InvoiceReminderService;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use Nowo\InvoiceKitBundle\Application\Port\IdGeneratorInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceTextsInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\PaymentRules;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentOrigin;
use Nowo\InvoiceKitBundle\Domain\Enum\ReminderStatus;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoicePayment;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAuditSinkInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceFeatureGateInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceMailSenderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTenantResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Read\ReminderOutcome;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\CallOrigin;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceOutgoingMail;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSentMailRef;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Throwable;

use function array_shift;

/**
 * The block D branches only a racing writer reaches: a concurrent payment with the same idempotency key committing
 * between the key's read and the insert (the winner answers, or IDEMP_002), a reminder step claimed by a concurrent
 * sweep (the unique row), and a lock conflict while recording a reminder that already left (CONFLICT_002).
 */
final class BlockDRaceBranchesTest extends TestCase
{
    private const ID = '0193a1b2-0000-7000-8000-000000000001';

    public function testDuplicateKeyAnswersTheWinnersPayment(): void
    {
        $hash    = PaymentRules::requestHash([self::ID, '100 EUR', '2026-01-02', 'transfer', '', 'manual']);
        $winner  = new InvoicePayment('p1', 'default', self::ID, new DateImmutable('2026-01-02'), 100, 'EUR', null, PaymentMethod::Transfer, null, 'bob', PaymentOrigin::Manual, 'k', $hash, new DateTimeImmutable());
        $outcome = $this->payments($winner)->record(new InvoiceId(self::ID), $this->input(100), 1);
        self::assertTrue($outcome->replayed);
        self::assertSame('p1', $outcome->payment->id);
        try {
            $this->payments($winner)->record(new InvoiceId(self::ID), $this->input(200), 1);
            self::fail('Another request on the key.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::IDEMPOTENCY_MISMATCH, $e->inputCode);
        }
        $this->expectException(DuplicateRowException::class);
        $this->payments(null)->record(new InvoiceId(self::ID), $this->input(100), 1);
    }

    public function testReminderStepClaimedConcurrentlyAndLockConflictWhileRecording(): void
    {
        $sender = $this->createStub(InvoiceMailSenderInterface::class);
        $sender->method('send')->willReturn(new InvoiceSentMailRef('m1'));
        $duplicate = new InvoiceReminderService($this->kit($this->runner([new DuplicateRowException(new RuntimeException('dup'))]), null), $this->createStub(InvoiceDocumentStoreInterface::class), $this->createStub(InvoiceTextsInterface::class), $sender);
        self::assertNull($duplicate->send(TenantRef::default(), new InvoiceId(self::ID))->step);
        $mail     = new InvoiceOutgoingMail(TenantRef::default(), self::ID, 'F1', ['a@example.com'], 'Reminder F1', 'Body', 'en', 'F1.pdf', '%PDF-1.4');
        $conflict = new ConcurrencyConflict(3, TransientFailureKind::Deadlock, 2, new RuntimeException('deadlock'));
        $service  = new InvoiceReminderService($this->kit($this->runner([[new ReminderOutcome(self::ID, 1, ReminderStatus::Pending, 1), $mail, 'r1'], $conflict]), null), $this->createStub(InvoiceDocumentStoreInterface::class), $this->createStub(InvoiceTextsInterface::class), $sender);
        try {
            $service->send(TenantRef::default(), new InvoiceId(self::ID));
            self::fail('Expected a conflict.');
        } catch (ConcurrencyConflict $e) {
            self::assertTrue($e->committed);
            self::assertSame($conflict, $e->getPrevious());
        }
    }

    public function testVoidOnADocumentThatTakesNoPaymentChangeIsAStateConflict(): void
    {
        // Defensive: the store answers a draft for the payment's invoice (no refund allowed): INV_002, nothing kept.
        $payment = new InvoicePayment('0193a1b2-0000-7000-8000-000000000002', 'default', self::ID, new DateImmutable('2026-01-02'), 100, 'EUR', null, PaymentMethod::Transfer, null, 'bob', PaymentOrigin::Manual, 'k', 'h', new DateTimeImmutable());
        $kit     = $this->kit(new class implements TransactionRunnerInterface {
            public function write(callable $work): mixed
            {
                return $work();
            }

            public function read(callable $work): mixed
            {
                return $work();
            }
        }, null, $payment);
        try {
            (new InvoicePaymentService($kit))->void('0193a1b2-0000-7000-8000-000000000002', 1);
            self::fail('Expected a state conflict.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::STATE, $e->conflictCode);
        }
        self::assertTrue($payment->isLive());
    }

    private function input(int $minor): PaymentInput
    {
        return new PaymentInput(new Money($minor, Currency::of('EUR')), new DateImmutable('2026-01-02'), PaymentMethod::Transfer, 'k');
    }

    private function payments(?InvoicePayment $winner): InvoicePaymentService
    {
        return new InvoicePaymentService($this->kit($this->runner([new DuplicateRowException(new RuntimeException('dup'))]), $winner));
    }

    private function kit(TransactionRunnerInterface $runner, ?InvoicePayment $winner, ?InvoicePayment $payment = null): KitSupport
    {
        $caller = $this->createStub(InvoiceCallerInterface::class);
        $caller->method('tenant')->willReturn(TenantRef::default());
        $caller->method('actor')->willReturn(new ActorRef('alice'));
        $caller->method('isGranted')->willReturn(true);
        $caller->method('origin')->willReturn(new CallOrigin());
        $gate = $this->createStub(InvoiceFeatureGateInterface::class);
        $gate->method('isEnabled')->willReturn(true);
        $tenants = $this->createStub(InvoiceTenantResolverInterface::class);
        $tenants->method('timeZoneOf')->willReturn('UTC');
        $store = $this->createStub(InvoiceStoreInterface::class);
        $store->method('invoice')->willReturn(new Invoice(self::ID, 'default', 'invoice', 'default', 'F', 'EUR', 2, 'en', 'alice', new DateTimeImmutable()));
        $store->method('paymentByKey')->willReturn($winner);
        $store->method('payment')->willReturn($payment);

        return new KitSupport(new InvoiceAccess($caller, $gate, $tenants, new MockClock('2026-06-01 10:00:00')), $store, $runner, $this->createStub(IdGeneratorInterface::class), $this->createStub(InvoiceAuditSinkInterface::class));
    }

    /**
     * A runner whose writes answer (or throw) `$writes` in turn and whose reads run.
     *
     * @param list<mixed> $writes
     */
    private function runner(array $writes): TransactionRunnerInterface
    {
        return new class($writes) implements TransactionRunnerInterface {
            /** @param list<mixed> $writes */
            public function __construct(private array $writes)
            {
            }

            public function write(callable $work): mixed
            {
                $next = array_shift($this->writes);

                return $next instanceof Throwable ? throw $next : $next;
            }

            public function read(callable $work): mixed
            {
                return $work();
            }
        };
    }
}
