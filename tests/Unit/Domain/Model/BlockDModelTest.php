<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Domain\Model;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentOrigin;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\ReminderStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoicePayment;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceReminder;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceSettings;
use Nowo\InvoiceKitBundle\Domain\Read\PaymentOutcome;
use Nowo\InvoiceKitBundle\Domain\Read\PaymentView;
use Nowo\InvoiceKitBundle\Domain\Read\ReminderOutcome;
use Nowo\InvoiceKitBundle\Domain\Tax\InvoiceTotalsCalculator;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceNumber;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function str_repeat;

/**
 * Block D on the aggregate and its records: payments and refunds move the paid / outstanding amounts and the payment
 * status in the same write (overpayment and over-refund refused), voids move them back, the reminder step and the
 * reminder schedule, and the payment / reminder rows and read models.
 */
final class BlockDModelTest extends TestCase
{
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-24 10:00:00', new DateTimeZone('UTC'));
    }

    private static function issued(DocumentType $type = DocumentType::Invoice): Invoice
    {
        $invoice = new Invoice('0193a0b4-1111-7aaa-8bbb-123456789abc', 'default', $type->value, 'default', 'F', 'EUR', 2, 'es', 'alice', self::now());
        $invoice->changeCustomer(null, new CustomerSnapshot('Buyer', new PostalAddress('ES', 'L1', null, '28001', 'City'), new TaxId('B58818501', 'ES')), self::now());
        $totals = InvoiceTotalsCalculator::compute([new LineInput(10_000, 10_000, 210_000)]);
        $invoice->issue(new InvoiceNumber('F2026-1', 'default', 'F2026-#', 1), new InvoiceSeries($type, 'default', 'F', 'F{YYYY}-{NUM}'), new DateImmutable('2026-12-24'), 'alice', ['legal_name' => 'S'], null, null, TaxScenario::Domestic, $totals, self::now());

        return $invoice;
    }

    public function testPaymentsMoveTheAmountsAndTheStatus(): void
    {
        $invoice = self::issued();
        $version = $invoice->getVersion();
        self::assertTrue($invoice->allows(InvoiceAction::Pay));
        self::assertSame(PaymentStatus::Unpaid, $invoice->derivedPaymentStatus());
        $invoice->recordPayment(2_100, self::now());
        self::assertSame(2_100, $invoice->getPaidMinor());
        self::assertSame(10_000, $invoice->getOutstandingMinor());
        self::assertSame(PaymentStatus::PartiallyPaid, $invoice->getPaymentStatus());
        self::assertSame($version + 1, $invoice->getVersion());
        try {
            $invoice->recordPayment(10_001, self::now());
            self::fail('No customer credit: a payment above the outstanding amount is refused.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::OVERPAYMENT, $e->inputCode);
            self::assertSame(['amount' => 'error.payment_exceeds_outstanding'], $e->errors);
        }
        $invoice->recordPayment(10_000, self::now());
        self::assertSame(PaymentStatus::Paid, $invoice->getPaymentStatus());
        self::assertSame(0, $invoice->getOutstandingMinor());
        // A refund beyond what was paid is refused; within it the invoice is owed again.
        try {
            $invoice->recordPayment(-12_101, self::now());
            self::fail('A refund beyond what was paid.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::REFUND_LIMIT, $e->inputCode);
        }
        $invoice->recordPayment(-100, self::now());
        self::assertSame(PaymentStatus::PartiallyPaid, $invoice->getPaymentStatus());
        // Voiding the refund puts it back to paid; voiding more than what was paid is refused.
        $invoice->reversePayment(-100, self::now());
        self::assertSame(PaymentStatus::Paid, $invoice->getPaymentStatus());
        try {
            $invoice->reversePayment(12_101, self::now());
            self::fail('Void the refunds first.');
        } catch (InvalidInputException $e) {
            self::assertSame(['payment' => 'error.void_exceeds_paid'], $e->errors);
        }
        $invoice->reversePayment(12_100, self::now());
        self::assertSame(PaymentStatus::Unpaid, $invoice->getPaymentStatus());
        self::assertSame(12_100, $invoice->getOutstandingMinor());
        try {
            $invoice->recordPayment(0, self::now());
            self::fail('A zero amount.');
        } catch (InvalidInputException $e) {
            self::assertSame(['amount' => 'error.payment_amount'], $e->errors);
        }
    }

    public function testRectificationAfterAPaymentMakesItRefundable(): void
    {
        $invoice = self::issued();
        $invoice->recordPayment(12_100, self::now());
        self::assertSame(Lifecycle::RectifiedPartially, $invoice->recordRectification(-2_420, false, self::now()));
        self::assertSame(-2_420, $invoice->getOutstandingMinor());
        self::assertSame(PaymentStatus::Refundable, $invoice->getPaymentStatus());
        // A further payment is refused (nothing outstanding); the refund of the difference settles it.
        $this->assertOverpaid($invoice, 1);
        $invoice->recordPayment(-2_420, self::now());
        self::assertSame(PaymentStatus::Paid, $invoice->getPaymentStatus());
        // An increase owed again: partially paid.
        $invoice->recordRectification(1_210, false, self::now());
        self::assertSame(PaymentStatus::PartiallyPaid, $invoice->getPaymentStatus());
        // Fully voided after a payment: refunds still allowed, payments not.
        $voided = self::issued();
        $voided->recordPayment(1_000, self::now());
        self::assertSame(Lifecycle::Voided, $voided->recordRectification(-12_100, true, self::now()));
        self::assertSame(PaymentStatus::Refundable, $voided->getPaymentStatus());
        self::assertFalse($voided->allows(InvoiceAction::Pay));
        self::assertTrue($voided->allows(InvoiceAction::Refund));
        try {
            $voided->recordPayment(1, self::now());
            self::fail('No payment of a voided invoice.');
        } catch (InvoiceLockedException) {
        }
        $voided->recordPayment(-1_000, self::now());
        self::assertSame(PaymentStatus::Unpaid, $voided->getPaymentStatus());
    }

    /**
     * @return iterable<string, array{DocumentType}>
     */
    public static function unpayable(): iterable
    {
        yield 'pro-forma' => [DocumentType::Proforma];
        yield 'rectifying' => [DocumentType::Rectifying];
    }

    #[DataProvider('unpayable')]
    public function testOnlyAnInvoiceTakesPayments(DocumentType $type): void
    {
        $document = self::issued($type);
        self::assertFalse($document->allows(InvoiceAction::Pay));
        self::assertFalse($document->allows(InvoiceAction::Refund));
        try {
            $document->recordPayment(100, self::now());
            self::fail('No payment.');
        } catch (InvoiceLockedException) {
        }
        $this->expectException(InvoiceLockedException::class);
        $document->reversePayment(100, self::now());
    }

    public function testADraftTakesNoPaymentNorReminder(): void
    {
        $draft = new Invoice('0193a0b4-1111-7aaa-8bbb-123456789abd', 'default', 'invoice', 'default', 'F', 'EUR', 2, 'es', 'alice', self::now());
        self::assertFalse($draft->allows(InvoiceAction::Pay));
        try {
            $draft->recordPayment(100, self::now());
            self::fail('No payment of a draft.');
        } catch (InvoiceLockedException) {
        }
        $this->expectException(InvoiceLockedException::class);
        $draft->markReminded(1, self::now());
    }

    public function testMarkRemindedKeepsTheVersion(): void
    {
        $invoice = self::issued();
        $version = $invoice->getVersion();
        self::assertNull($invoice->getLastReminderStep());
        $later = self::now()->modify('+1 day');
        $invoice->markReminded(2, $later);
        self::assertSame(2, $invoice->getLastReminderStep());
        self::assertSame($version, $invoice->getVersion());
        self::assertEquals($later, $invoice->getUpdatedAt());
    }

    public function testPaymentRowAndItsVoid(): void
    {
        $payment = new InvoicePayment('p1', 'default', 'i1', new DateImmutable('2026-12-20'), -500, 'USD', -460, PaymentMethod::Card, 'ref', 'alice', PaymentOrigin::Gateway, 'k1', 'h1', self::now());
        self::assertSame('p1', $payment->getId());
        self::assertSame('default', $payment->getTenantId());
        self::assertSame('i1', $payment->getInvoiceId());
        self::assertSame('2026-12-20', $payment->getPaidOn()->value);
        self::assertSame(-500, $payment->getAmountMinor());
        self::assertSame('USD', $payment->getCurrency());
        self::assertSame(-460, $payment->getAmountEurMinor());
        self::assertSame(PaymentMethod::Card, $payment->getMethod());
        self::assertSame('ref', $payment->getReference());
        self::assertSame('alice', $payment->getActorId());
        self::assertSame(PaymentOrigin::Gateway, $payment->getOrigin());
        self::assertSame('k1', $payment->getIdempotencyKey());
        self::assertSame('h1', $payment->getRequestHash());
        self::assertEquals(self::now(), $payment->getCreatedAt());
        self::assertTrue($payment->isLive());
        self::assertNull($payment->getVoidedAt());
        self::assertNull($payment->getVoidedBy());
        $payment->void('bob', self::now());
        self::assertFalse($payment->isLive());
        self::assertSame('bob', $payment->getVoidedBy());
        self::assertEquals(self::now(), $payment->getVoidedAt());
        $this->expectException(InvoiceLockedException::class);
        $payment->void('bob', self::now());
    }

    public function testReminderRow(): void
    {
        $reminder = new InvoiceReminder('r1', 'default', 'i1', 0, new DateImmutable('2026-12-20'), ReminderStatus::Pending, 2, self::now());
        self::assertSame('r1', $reminder->getId());
        self::assertSame('default', $reminder->getTenantId());
        self::assertSame('i1', $reminder->getInvoiceId());
        self::assertSame(0, $reminder->getStep());
        self::assertSame('2026-12-20', $reminder->getDueOn()->value);
        self::assertSame(ReminderStatus::Pending, $reminder->getStatus());
        self::assertSame(2, $reminder->getRecipientCount());
        self::assertEquals(self::now(), $reminder->getCreatedAt());
        self::assertNull($reminder->getMailRef());
        self::assertNull($reminder->getSentAt());
        $reminder->complete('m1', self::now());
        self::assertSame(ReminderStatus::Sent, $reminder->getStatus());
        self::assertSame('m1', $reminder->getMailRef());
        self::assertEquals(self::now(), $reminder->getSentAt());
        $reminder->complete(null, self::now());
        self::assertSame(ReminderStatus::Failed, $reminder->getStatus());
        self::assertNull($reminder->getSentAt());
    }

    public function testReadModels(): void
    {
        $eur  = Currency::of('EUR');
        $view = new PaymentView('p1', 'i1', new DateImmutable('2026-12-20'), new Money(-100, $eur), null, PaymentMethod::Cash, null, 'alice', PaymentOrigin::Manual, self::now());
        self::assertTrue($view->isLive());
        self::assertTrue($view->isRefund());
        $voided = new PaymentView('p1', 'i1', new DateImmutable('2026-12-20'), new Money(100, $eur), null, PaymentMethod::Cash, null, 'alice', PaymentOrigin::Manual, self::now(), self::now(), 'bob');
        self::assertFalse($voided->isLive());
        self::assertFalse($voided->isRefund());
        $outcome = new PaymentOutcome($view, PaymentStatus::Paid, new Money(100, $eur), new Money(0, $eur), 3);
        self::assertFalse($outcome->replayed);
        self::assertSame(3, $outcome->version);
        $none = new ReminderOutcome('i1');
        self::assertNull($none->step);
        self::assertNull($none->status);
        self::assertSame(0, $none->recipientCount);
    }

    public function testReminderSchedule(): void
    {
        $due   = new DateImmutable('2026-12-10');
        $rules = new ReminderSettings(true, 3, 7, 4);
        // Before the due date: step 0 within the lead, once.
        self::assertNull($rules->nextStep(null, $due, new DateImmutable('2026-12-06')));
        self::assertSame(0, $rules->nextStep(null, $due, new DateImmutable('2026-12-07')));
        self::assertSame(0, $rules->nextStep(null, $due, $due));
        self::assertNull($rules->nextStep(0, $due, $due));
        // After it: step 1 the day after, step 2 seven days later, at most 3; a late sweep sends the latest step once.
        self::assertSame(1, $rules->nextStep(0, $due, new DateImmutable('2026-12-11')));
        self::assertNull($rules->nextStep(1, $due, new DateImmutable('2026-12-17')));
        self::assertSame(2, $rules->nextStep(1, $due, new DateImmutable('2026-12-18')));
        self::assertSame(3, $rules->nextStep(null, $due, new DateImmutable('2027-03-01')));
        self::assertNull($rules->nextStep(3, $due, new DateImmutable('2027-03-01')));
        self::assertSame('2026-12-07', $rules->dueOn(0, $due)->value);
        self::assertSame('2026-12-11', $rules->dueOn(1, $due)->value);
        self::assertSame('2026-12-25', $rules->dueOn(3, $due)->value);
        // Without a lead: nothing before the due date. Off: nothing at all.
        self::assertNull((new ReminderSettings(true))->nextStep(null, $due, $due));
        self::assertNull((new ReminderSettings())->nextStep(null, $due, new DateImmutable('2027-01-01')));
        self::assertTrue($rules->equals(new ReminderSettings(true, 3, 7, 4)));
        self::assertFalse($rules->equals(new ReminderSettings(true, 3, 7, 4, 'S')));
        // At most M in total: the reminder before the due date counts (ZPR-11).
        self::assertSame(3, $rules->afterCount());
        self::assertSame(3, (new ReminderSettings(true, 0, 7, 3))->afterCount());
        $only = new ReminderSettings(true, 3, 7, 1);
        self::assertSame(0, $only->afterCount());
        self::assertSame(0, $only->nextStep(null, $due, $due));
        self::assertNull($only->nextStep(null, $due, new DateImmutable('2027-03-01')));
        self::assertSame([], (new ReminderSettings())->dueWindows($due));
        self::assertEquals([[null, $due, $due->plusDays(3)]], $only->dueWindows($due));
        self::assertEquals([[null, null, $due->plusDays(-1)], [0, null, $due->plusDays(-1)], [1, null, $due->plusDays(-8)]], (new ReminderSettings(true, 0, 7, 2))->dueWindows($due));
        self::assertSame(-10, $due->daysTo(new DateImmutable('2026-11-30')));
        self::assertSame(21, $due->daysTo(new DateImmutable('2026-12-31')));
    }

    public function testStoredDatesNeverShiftWithThePhpZone(): void
    {
        // CI with TZ=Europe/Madrid: Doctrine hydrates a DATE at midnight in PHP's zone; the business date stays the same.
        $madrid   = new DateTimeImmutable('2026-11-29 00:00:00', new DateTimeZone('Europe/Madrid'));
        $payment  = new InvoicePayment('p1', 'default', 'i1', new DateImmutable('2026-11-29'), 100, 'EUR', null, PaymentMethod::Transfer, null, 'alice', PaymentOrigin::Manual, 'k1', 'h1', self::now());
        $reminder = new InvoiceReminder('r1', 'default', 'i1', 0, new DateImmutable('2026-11-29'), ReminderStatus::Pending, 1, self::now());
        (new ReflectionProperty(InvoicePayment::class, 'paidOn'))->setValue($payment, $madrid);
        (new ReflectionProperty(InvoiceReminder::class, 'dueOn'))->setValue($reminder, $madrid);
        self::assertSame('2026-11-29', $payment->getPaidOn()->value);
        self::assertSame('2026-11-29', $reminder->getDueOn()->value);
    }

    public function testReminderSettingsRefuseOutOfRange(): void
    {
        try {
            new ReminderSettings(true, 61, 0, 13, "two\nlines", str_repeat('b', 10_001));
            self::fail('Out of range.');
        } catch (InvalidInputException $e) {
            self::assertSame(['reminder_days_before' => 'error.reminder_days_before', 'reminder_every_days' => 'error.reminder_every_days', 'reminder_max' => 'error.reminder_max', 'reminder_subject' => 'error.subject', 'reminder_body' => 'error.text'], $e->errors);
        }
        $settings = new InvoiceSettings('default', 6, null, null, self::now());
        self::assertTrue($settings->getReminders()->equals(new ReminderSettings()));
        $settings->changeReminders(new ReminderSettings(true, 2, 5, 4, 'S {number}', 'B'), self::now());
        self::assertTrue($settings->getReminders()->equals(new ReminderSettings(true, 2, 5, 4, 'S {number}', 'B')));
    }

    private function assertOverpaid(Invoice $invoice, int $amount): void
    {
        try {
            $invoice->recordPayment($amount, self::now());
            self::fail('Overpaid.');
        } catch (InvalidInputException $e) {
            self::assertSame(InvalidInputException::OVERPAYMENT, $e->inputCode);
        }
    }
}
