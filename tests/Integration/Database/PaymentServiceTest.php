<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\PaymentInput;
use Nowo\InvoiceKitBundle\Application\Input\RectificationInput;
use Nowo\InvoiceKitBundle\Application\InvoicePaymentServiceInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\RectificationServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentOrigin;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceEvent;
use Nowo\InvoiceKitBundle\Domain\Event\InvoicePaid;
use Nowo\InvoiceKitBundle\Domain\Event\InvoicePaymentRecorded;
use Nowo\InvoiceKitBundle\Domain\Event\InvoicePaymentVoided;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Model\InvoicePayment;
use Nowo\InvoiceKitBundle\Domain\Read\PaymentOutcome;
use Nowo\InvoiceKitBundle\Domain\Read\PaymentView;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestPayLinks;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestSeriesProvider;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\Host;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_map;
use function array_values;
use function json_encode;
use function str_starts_with;

/**
 * Payments and refunds (block D, FR-040) on a real database: record, replay of the same key, another request on a used
 * key, overpayment and over-refund refused, mark as paid, void, the gateway door, the EUR counter-value, the status
 * after a rectification, the audit (no amount, no reference) and the events, the access checks and the GDPR export and
 * erasure of the actors.
 */
final class PaymentServiceTest extends InvoiceTestCase
{
    public function testRecordReplayAndRules(): void
    {
        $id = $this->issuedInvoice();
        /** @var list<InvoiceEvent> $events */
        $events     = [];
        $dispatcher = $this->inner(EventDispatcherInterface::class);
        foreach ([InvoicePaymentRecorded::class, InvoicePaid::class, InvoicePaymentVoided::class] as $class) {
            $dispatcher->addListener($class, static function (InvoiceEvent $e) use (&$events): void {
                $events[] = $e;
            });
        }
        $first = $this->payments()->record(new InvoiceId($id), $this->input(5_000, 'k-1', 'TRF 42'), $this->version($id));
        self::assertFalse($first->replayed);
        self::assertSame(PaymentStatus::PartiallyPaid, $first->status);
        self::assertSame(5_000, $first->paid->minor);
        self::assertSame(7_100, $first->outstanding->minor);
        self::assertSame($this->version($id), $first->version);
        self::assertSame(PaymentMethod::Transfer, $first->payment->method);
        self::assertSame(PaymentOrigin::Manual, $first->payment->origin);
        self::assertSame('alice', $first->payment->actorId);
        self::assertNull($first->payment->amountEur);
        // The same request again (an old version too): the first payment, nothing written.
        $again = $this->payments()->record(new InvoiceId($id), $this->input(5_000, 'k-1', 'TRF 42'), 1);
        self::assertTrue($again->replayed);
        self::assertSame($first->payment->id, $again->payment->id);
        self::assertCount(1, $this->payments()->list(new InvoiceId($id)));
        // The key with another request.
        $this->refused(fn (): PaymentOutcome => $this->payments()->record(new InvoiceId($id), $this->input(5_001, 'k-1'), $this->version($id)), InvalidInputException::IDEMPOTENCY_MISMATCH, ['idempotency_key' => 'error.idempotency_key_reused']);
        // Stale version, overpayment, a refund beyond what was paid.
        $this->conflict(fn (): PaymentOutcome => $this->payments()->record(new InvoiceId($id), $this->input(100, 'k-2'), 1), ConflictException::STALE);
        $this->refused(fn (): PaymentOutcome => $this->payments()->record(new InvoiceId($id), $this->input(7_101, 'k-3'), $this->version($id)), InvalidInputException::OVERPAYMENT, ['amount' => 'error.payment_exceeds_outstanding']);
        $this->refused(fn (): PaymentOutcome => $this->payments()->record(new InvoiceId($id), $this->input(-5_001, 'k-4'), $this->version($id)), InvalidInputException::REFUND_LIMIT, ['amount' => 'error.refund_exceeds_paid']);
        // Input rules before any unit.
        $this->refused(fn (): PaymentOutcome => $this->payments()->record(new InvoiceId($id), new PaymentInput(new Money(0, Currency::of('EUR')), new DateImmutable('2026-12-31'), PaymentMethod::Card, 'bad key', '4111 1111 1111 1111'), $this->version($id)), InvalidInputException::INPUT, ['idempotency_key' => 'error.idempotency_key', 'amount' => 'error.payment_amount', 'paid_on' => 'error.payment_date', 'reference' => 'error.payment_reference_card']);
        $this->refused(fn (): PaymentOutcome => $this->payments()->record(new InvoiceId($id), $this->input(100, 'k-5', "two\nlines"), $this->version($id)), InvalidInputException::INPUT, ['reference' => 'error.payment_reference']);
        $this->refused(fn (): PaymentOutcome => $this->payments()->record(new InvoiceId($id), new PaymentInput(new Money(100, Currency::of('USD')), new DateImmutable('2026-11-29'), PaymentMethod::Cash, 'k-6'), $this->version($id)), InvalidInputException::INPUT, ['amount' => 'error.payment_currency']);
        // Mark as paid: the rest; then nothing outstanding.
        $paid = $this->payments()->markPaid(new InvoiceId($id), new DateImmutable('2026-11-29'), PaymentMethod::Cash, $this->version($id), 'k-7');
        self::assertSame(PaymentStatus::Paid, $paid->status);
        self::assertSame(7_100, $paid->payment->amount->minor);
        $this->refused(fn (): PaymentOutcome => $this->payments()->markPaid(new InvoiceId($id), new DateImmutable('2026-11-29'), PaymentMethod::Cash, $this->version($id), 'k-8'), InvalidInputException::OVERPAYMENT, ['amount' => 'error.nothing_outstanding']);
        // A refund, its void (stale first, then twice), and a payment void that would leave less than nothing paid.
        $refund = $this->payments()->record(new InvoiceId($id), $this->input(-1_000, 'k-9'), $this->version($id));
        self::assertTrue($refund->payment->isRefund());
        self::assertSame(PaymentStatus::PartiallyPaid, $refund->status);
        $this->conflict(fn (): PaymentOutcome => $this->payments()->void($refund->payment->id, 1), ConflictException::STALE);
        $voided = $this->payments()->void($refund->payment->id, $this->version($id));
        self::assertSame(PaymentStatus::Paid, $voided->status);
        self::assertFalse($voided->payment->isLive());
        self::assertSame('alice', $voided->payment->voidedBy);
        $this->conflict(fn (): PaymentOutcome => $this->payments()->void($refund->payment->id, $this->version($id)), ConflictException::STATE);
        $this->payments()->record(new InvoiceId($id), $this->input(-1_000, 'k-10'), $this->version($id));
        self::assertSame(PaymentStatus::PartiallyPaid, $this->payments()->void($first->payment->id, $this->version($id))->status);
        $this->refused(fn (): PaymentOutcome => $this->payments()->void($paid->payment->id, $this->version($id)), InvalidInputException::REFUND_LIMIT, ['payment' => 'error.void_exceeds_paid']);
        $this->notAvailable(fn (): PaymentOutcome => $this->payments()->void('not-an-id', 1));
        $this->notAvailable(fn (): PaymentOutcome => $this->payments()->void('0193a0b4-1111-7aaa-8bbb-123456789abc', 1));
        $list = $this->payments()->list(new InvoiceId($id));
        self::assertCount(4, $list);
        self::assertSame(['TRF 42', null, null, null], array_map(static fn (PaymentView $p): ?string => $p->reference, $list));
        self::assertSame(6_100, $this->reader()->get($id)->invoice->totalMinor - $this->reader()->get($id)->invoice->outstandingMinor);
        self::assertSame([InvoicePaymentRecorded::class, InvoicePaymentRecorded::class, InvoicePaid::class, InvoicePaymentRecorded::class, InvoicePaymentVoided::class, InvoicePaid::class, InvoicePaymentRecorded::class, InvoicePaymentVoided::class], array_map(static fn (object $e): string => $e::class, $events));
        // The audit never carries an amount nor the reference.
        $audit = array_values(array_filter($this->st()->audit, static fn (AuditEntry $e): bool => str_starts_with($e->action, 'invoice.payment')));
        self::assertSame(['invoice.payment_recorded', 'invoice.payment_recorded', 'invoice.payment_recorded', 'invoice.payment_voided', 'invoice.payment_recorded', 'invoice.payment_voided'], array_map(static fn (AuditEntry $e): string => $e->action, $audit));
        self::assertSame(['payment' => $first->payment->id, 'method' => 'transfer', 'origin' => 'manual', 'kind' => 'payment'], $audit[0]->data);
        self::assertSame('refund', $audit[3]->data['kind']);
        self::assertSame('payment', $audit[5]->data['kind']);
        self::assertStringNotContainsString('TRF', (string) json_encode(array_map(static fn (AuditEntry $e): array => $e->data, $audit)));
    }

    public function testOnlyIssuedInvoicesTakePaymentsAndAccess(): void
    {
        $this->kit();
        $this->issuer();
        $draft = $this->draft();
        $this->conflict(fn (): PaymentOutcome => $this->payments()->record(new InvoiceId($draft), $this->input(100, 'd-1'), $this->version($draft)), ConflictException::STATE);
        $this->conflict(fn (): PaymentOutcome => $this->payments()->markPaid(new InvoiceId($draft), new DateImmutable('2026-11-29'), PaymentMethod::Cash, $this->version($draft), 'd-2'), ConflictException::STATE);
        $this->notAvailable(fn (): PaymentOutcome => $this->payments()->record(new InvoiceId('0193a0b4-1111-7aaa-8bbb-123456789abc'), $this->input(100, 'd-3'), 1));
        self::assertSame([], $this->payments()->list(new InvoiceId($draft)));
        self::assertNull($this->payments()->payLink(new InvoiceId($draft)));
        $this->st()->grants['issue'] = false;
        try {
            $this->payments()->record(new InvoiceId($draft), $this->input(100, 'd-4'), 1);
            self::fail('Issue is needed.');
        } catch (AccessDeniedException) {
        }
        self::assertSame([], $this->payments()->list(new InvoiceId($draft)));
        $this->st()->grants['amounts_view'] = false;
        $this->expectException(AccessDeniedException::class);
        $this->payments()->list(new InvoiceId($draft));
    }

    public function testEurCounterValueAndRectification(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->rates['USD'] = new ExchangeRate(Currency::of('USD'), 1_100_000, new DateImmutable('2026-11-29'));
        $usd                      = $this->draft(new DraftInput(customer: self::customer(), currency: 'USD', lines: [new DraftLineInput('Work', 10_000, 10_000, 210_000)]));
        $this->issue($usd);
        $paid = $this->payments()->record(new InvoiceId($usd), new PaymentInput(new Money(12_100, Currency::of('USD')), new DateImmutable('2026-11-29'), PaymentMethod::Transfer, 'u-1'), $this->version($usd));
        self::assertSame(11_000, $paid->payment->amountEur?->minor);
        self::assertSame('EUR', $paid->payment->amountEur->currency->code);
        self::assertSame(PaymentStatus::Paid, $paid->status);
        // A rectifying invoice after the payment: refundable, refunded with a negative payment.
        $draft = $this->service($this->c, RectificationServiceInterface::class)->createDraft(new InvoiceId($usd), new RectificationInput(RectificationKind::Differences, RectificationCause::R1, null, [new DraftLineInput('Discount', 10_000, -2_000, 210_000)]))->id;
        $this->issue($draft);
        self::assertSame(PaymentStatus::Refundable, $this->reader()->get($usd)->invoice->payment);
        self::assertSame(-2_420, $this->reader()->get($usd)->invoice->outstandingMinor);
        // The rectifying invoice itself takes no payment.
        $this->conflict(fn (): PaymentOutcome => $this->payments()->record(new InvoiceId($draft), new PaymentInput(new Money(100, Currency::of('USD')), new DateImmutable('2026-11-29'), PaymentMethod::Transfer, 'u-2'), $this->version($draft)), ConflictException::STATE);
        $refund = $this->payments()->record(new InvoiceId($usd), new PaymentInput(new Money(-2_420, Currency::of('USD')), new DateImmutable('2026-11-29'), PaymentMethod::Transfer, 'u-3'), $this->version($usd));
        self::assertSame(PaymentStatus::Paid, $refund->status);
        self::assertSame(-2_200, $refund->payment->amountEur?->minor);
    }

    public function testGatewayDoorAndPayLink(): void
    {
        $this->c = $this->boot(['series' => ['provider' => TestSeriesProvider::class], 'payments' => ['link_provider' => 'test.pay_links', 'system_actor' => 'webhook']], static function (ContainerConfigurator $container, string $url): void {
            Host::standard()($container, $url);
            $container->services()->set('test.pay_links', TestPayLinks::class)->public();
        });
        $this->issuer();
        $id = $this->draft();
        $this->issue($id);
        self::assertSame('https://pay.example.com/' . $id . '/12100', $this->payments()->payLink(new InvoiceId($id)));
        $this->st()->actor = null;
        $tenant            = TenantRef::default();
        $paid              = $this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(2_100, Currency::of('EUR')), 'stripe', 'pi_123', 'evt_1');
        self::assertSame(PaymentOrigin::Gateway, $paid->payment->origin);
        self::assertSame(PaymentMethod::Gateway, $paid->payment->method);
        self::assertSame('webhook', $paid->payment->actorId);
        self::assertSame('stripe:pi_123', $paid->payment->reference);
        self::assertSame('2026-11-29', $paid->payment->paidOn->value);
        // A repeated webhook is a no-op.
        self::assertTrue($this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(2_100, Currency::of('EUR')), 'stripe', 'pi_123', 'evt_1')->replayed);
        $this->refused(fn (): PaymentOutcome => $this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(2_100, Currency::of('USD')), 'stripe', 'pi_124', 'evt_2'), InvalidInputException::INPUT, ['amount' => 'error.payment_currency']);
        $this->refused(fn (): PaymentOutcome => $this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(-1, Currency::of('EUR')), 'stripe', 'pi_125', 'evt_3'), InvalidInputException::INPUT, ['amount' => 'error.payment_amount']);
        $this->refused(fn (): PaymentOutcome => $this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(1, Currency::of('EUR')), 'Stripe!', 'pi', 'evt_4'), InvalidInputException::INPUT, ['gateway' => 'error.payment_gateway']);
        $this->refused(fn (): PaymentOutcome => $this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(1, Currency::of('EUR')), 'stripe', '4111111111111111', 'evt_5'), InvalidInputException::INPUT, ['reference' => 'error.payment_reference']);
        $this->refused(fn (): PaymentOutcome => $this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(10_001, Currency::of('EUR')), 'stripe', 'pi_126', 'evt_6'), InvalidInputException::OVERPAYMENT, ['amount' => 'error.payment_exceeds_outstanding']);
        // Another tenant's invoice is not there; the gate still applies.
        $this->notAvailable(fn (): PaymentOutcome => $this->payments()->recordFromGateway(new TenantRef('other'), new InvoiceId($id), new Money(1, Currency::of('EUR')), 'stripe', 'pi', 'evt_7'));
        $this->st()->gate = false;
        $this->notAvailable(fn (): PaymentOutcome => $this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(1, Currency::of('EUR')), 'stripe', 'pi', 'evt_8'));
        $this->st()->gate  = true;
        $this->st()->actor = 'alice';
        $this->payments()->markPaid(new InvoiceId($id), new DateImmutable('2026-11-29'), PaymentMethod::Cash, $this->version($id), 'k-1');
        self::assertNull($this->payments()->payLink(new InvoiceId($id)));
    }

    public function testRowsAreInsertOnlyAndActorsArePseudonymised(): void
    {
        $id                = $this->issuedInvoice();
        $p                 = $this->payments()->record(new InvoiceId($id), $this->input(1_000, 'g-1'), $this->version($id));
        $this->st()->actor = 'bob';
        $this->payments()->void($p->payment->id, $this->version($id));
        $export = $this->gdpr()->exportActor(TenantRef::default(), 'bob');
        self::assertContains(['id' => $id, 'payment' => $p->payment->id, 'recorded' => null, 'voided' => '2026-11-29T10:00:00+00:00'], $export);
        self::assertContains(['id' => $id, 'payment' => $p->payment->id, 'recorded' => '2026-11-29T10:00:00+00:00', 'voided' => null], $this->gdpr()->exportActor(TenantRef::default(), 'alice'));
        self::assertGreaterThanOrEqual(1, $this->gdpr()->onActorErasure(TenantRef::default(), 'bob', 'erased-1'));
        $row = $this->payments()->list(new InvoiceId($id))[0];
        self::assertSame('erased-1', $row->voidedBy);
        self::assertSame('alice', $row->actorId);
        $this->gdpr()->onActorErasure(TenantRef::default(), 'alice', 'erased-2');
        self::assertSame('erased-2', $this->payments()->list(new InvoiceId($id))[0]->actorId);
        // The guard: no edit but the void, no delete.
        $em    = $this->em();
        $store = $this->inner(InvoiceStoreInterface::class);
        $row   = $store->payment(TenantRef::default(), $p->payment->id);
        self::assertInstanceOf(InvoicePayment::class, $row);
        self::assertNull($store->payment(new TenantRef('other'), $p->payment->id));
        self::assertNull($store->paymentByKey(TenantRef::default(), PaymentOrigin::Manual, 'G-1'));
        self::assertNull($store->paymentByKey(TenantRef::default(), PaymentOrigin::Gateway, 'g-1'));
        $em->remove($row);
        try {
            $em->flush();
            self::fail('A payment is never deleted.');
        } catch (InvoiceLockedException) {
        }
        $em->clear();
        $fresh = $store->payment(TenantRef::default(), $p->payment->id);
        self::assertInstanceOf(InvoicePayment::class, $fresh);
        (new ReflectionProperty(InvoicePayment::class, 'reference'))->setValue($fresh, 'edited');
        try {
            $em->flush();
            self::fail('A payment is never edited.');
        } catch (InvoiceLockedException) {
        }
        $em->clear();
        $fresh = $store->payment(TenantRef::default(), $p->payment->id);
        self::assertInstanceOf(InvoicePayment::class, $fresh);
        (new ReflectionProperty(InvoicePayment::class, 'voidedBy'))->setValue($fresh, 'someone');
        try {
            $em->flush();
            self::fail('A void is set once.');
        } catch (InvoiceLockedException) {
        }
        $em->clear();
    }

    public function testGatewayRedeliveryNamespacesRefundsAndDates(): void
    {
        $id     = $this->issuedInvoice();
        $tenant = TenantRef::default();
        $events = [];
        $this->inner(EventDispatcherInterface::class)->addListener(InvoicePaid::class, static function (InvoicePaid $e) use (&$events): void {
            $events[] = $e;
        });
        // A manual payment whose key is a gateway event id never blocks the gateway's own event (ZPR-2).
        $this->payments()->record(new InvoiceId($id), $this->input(1_000, 'evt_1'), $this->version($id));
        // The event's own date; before the issue date it is refused (ZPR-9).
        $this->refused(fn (): PaymentOutcome => $this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(2_000, Currency::of('EUR')), 'stripe', 'pi_1', 'evt_1', new DateImmutable('2026-11-28')), InvalidInputException::INPUT, ['paid_on' => 'error.payment_date_before_issue']);
        $paid = $this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(2_000, Currency::of('EUR')), 'stripe', 'pi_1', 'evt_1', new DateImmutable('2026-11-29'));
        self::assertFalse($paid->replayed);
        self::assertSame(3_000, $paid->paid->minor);
        // The gateway redelivers the event the next day (its response was lost): the first payment answers (ZPR-1).
        $this->clock()->modify('+1 day');
        $again = $this->payments()->recordFromGateway($tenant, new InvoiceId($id), new Money(2_000, Currency::of('EUR')), 'stripe', 'pi_1', 'evt_1');
        self::assertTrue($again->replayed);
        self::assertSame($paid->payment->id, $again->payment->id);
        self::assertSame('2026-11-29', $again->payment->paidOn->value);
        // A gateway refund (ZPR-4): idempotent, limited to what was paid, stored negative.
        $refund = $this->payments()->refundFromGateway($tenant, new InvoiceId($id), new Money(500, Currency::of('EUR')), 'stripe', 're_1', 'evt_r1');
        self::assertSame(-500, $refund->payment->amount->minor);
        self::assertSame('2026-11-30', $refund->payment->paidOn->value);
        self::assertTrue($this->payments()->refundFromGateway($tenant, new InvoiceId($id), new Money(500, Currency::of('EUR')), 'stripe', 're_1', 'evt_r1')->replayed);
        $this->refused(fn (): PaymentOutcome => $this->payments()->refundFromGateway($tenant, new InvoiceId($id), new Money(9_000, Currency::of('EUR')), 'stripe', 're_2', 'evt_r2'), InvalidInputException::REFUND_LIMIT, ['amount' => 'error.refund_exceeds_paid']);
        $this->refused(fn (): PaymentOutcome => $this->payments()->refundFromGateway($tenant, new InvoiceId($id), new Money(0, Currency::of('EUR')), 'stripe', 're_3', 'evt_r3'), InvalidInputException::INPUT, ['amount' => 'error.payment_amount']);
        // Paid in full, then the refund is voided: back to paid, InvoicePaid again (ZPR-10).
        $this->payments()->markPaid(new InvoiceId($id), new DateImmutable('2026-11-30'), PaymentMethod::Transfer, $this->version($id), 'k-full');
        self::assertCount(1, $events);
        $back = $this->payments()->refundFromGateway($tenant, new InvoiceId($id), new Money(100, Currency::of('EUR')), 'stripe', 're_4', 'evt_r4');
        self::assertSame(PaymentStatus::PartiallyPaid, $back->status);
        $void = $this->payments()->void($back->payment->id, $this->version($id));
        self::assertSame(PaymentStatus::Paid, $void->status);
        self::assertCount(2, $events);
        // The customer's export lists the payments with their references (ZPR-7).
        $export   = $this->gdpr()->export($tenant, null, ['buyer@example.com']);
        $payments = $export[0]['payments'] ?? null;
        self::assertIsArray($payments);
        self::assertContains(['id' => $paid->payment->id, 'paid_on' => '2026-11-29', 'amount' => 2_000, 'currency' => 'EUR', 'method' => 'gateway', 'reference' => 'stripe:pi_1', 'voided' => null], $payments);
        // The retention redaction clears a reference (the guard allows nothing else but the void).
        $store = $this->inner(InvoiceStoreInterface::class);
        $row   = $store->payment($tenant, $paid->payment->id);
        self::assertInstanceOf(InvoicePayment::class, $row);
        $row->redactReference();
        $this->em()->flush();
        $this->em()->clear();
        self::assertNull($store->payment($tenant, $paid->payment->id)?->getReference());
    }

    private function issuedInvoice(): string
    {
        $this->kit();
        $this->issuer();
        $id = $this->draft();
        $this->issue($id);

        return $id;
    }

    private function payments(): InvoicePaymentServiceInterface
    {
        return $this->service($this->c, InvoicePaymentServiceInterface::class);
    }

    private function em(): EntityManagerInterface
    {
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function input(int $minor, string $key, ?string $reference = null): PaymentInput
    {
        return new PaymentInput(new Money($minor, Currency::of('EUR')), new DateImmutable('2026-11-29'), PaymentMethod::Transfer, $key, $reference);
    }

    /**
     * @param array<string, string> $errors
     */
    private function refused(callable $call, string $code, array $errors): void
    {
        try {
            $call();
            self::fail('Expected a refusal.');
        } catch (InvalidInputException $e) {
            self::assertSame($code, $e->inputCode);
            self::assertSame($errors, $e->errors);
        }
    }

    private function conflict(callable $call, string $code): void
    {
        try {
            $call();
            self::fail('Expected a conflict.');
        } catch (ConflictException $e) {
            self::assertSame($code, $e->conflictCode);
        }
    }

    private function notAvailable(callable $call): void
    {
        try {
            $call();
            self::fail('Expected not available.');
        } catch (NotAvailableException) {
            self::addToAssertionCount(1);
        }
    }
}
