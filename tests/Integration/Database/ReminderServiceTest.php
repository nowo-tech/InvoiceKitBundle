<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Application\Input\SettingsInput;
use Nowo\InvoiceKitBundle\Application\InvoicePaymentServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReminderServiceInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Enum\ReminderStatus;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceReminderSent;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Read\DeliveryView;
use Nowo\InvoiceKitBundle\Domain\Read\ReminderOutcome;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestPayLinks;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestSeriesProvider;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\Host;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_map;
use function array_reverse;
use function array_values;
use function count;

/**
 * Payment reminders (block D2, FR-041) on a real database, the clock on 2026-11-29: off by default; the steps due (one
 * before the due date, then after it), the claim recorded before the mail, a step never sent twice, no recipient ⇒
 * skipped, a refused mail ⇒ failed (the step stays used), the kit's default texts and the tenant's templates with the
 * Pay link, the delivery of kind `reminder` (the send count unchanged), the audit and the event.
 */
final class ReminderServiceTest extends InvoiceTestCase
{
    public function testOffByDefault(): void
    {
        $this->kit();
        $this->issuer();
        $id = $this->invoiceDue('2026-11-20');
        self::assertSame([], $this->reminders()->dueFor(TenantRef::default(), new DateImmutable('2026-11-29')));
        self::assertNull($this->reminders()->send(TenantRef::default(), new InvoiceId($id))->step);
        $this->enable(new ReminderSettings());
        self::assertSame([], $this->reminders()->dueFor(TenantRef::default(), new DateImmutable('2026-11-29')));
        // The existing row: changed, then saved again unchanged.
        $this->enable(new ReminderSettings(true, 1, 2, 3));
        $this->enable(new ReminderSettings(true, 1, 2, 3));
        self::assertCount(1, $this->reminders()->dueFor(TenantRef::default(), new DateImmutable('2026-11-29')));
    }

    public function testStepsClaimsAndOutcomes(): void
    {
        $this->kit();
        $this->issuer();
        $late   = $this->invoiceDue('2026-11-20');
        $silent = $this->invoiceDue('2026-11-28', false);
        $soon   = $this->invoiceDue('2026-12-01');
        $later  = $this->invoiceDue('2026-12-20');
        $paid   = $this->invoiceDue('2026-11-01');
        $noDue  = $this->invoiceDue(null);
        $draft  = $this->draft(new DraftInput(customer: self::customer(), dueDate: new DateImmutable('2026-11-01'), lines: [new DraftLineInput('Work', 10_000, 10_000, 210_000)]));
        $this->service($this->c, InvoicePaymentServiceInterface::class)->markPaid(new InvoiceId($paid), new DateImmutable('2026-11-29'), PaymentMethod::Transfer, $this->version($paid), 'paid-1');
        $this->enable(new ReminderSettings(true, 3, 7, 4));
        /** @var list<InvoiceReminderSent> $events */
        $events = [];
        $this->inner(EventDispatcherInterface::class)->addListener(InvoiceReminderSent::class, static function (InvoiceReminderSent $e) use (&$events): void {
            $events[] = $e;
        });
        $tenant = TenantRef::default();
        $due    = $this->reminders()->dueFor($tenant, new DateImmutable('2026-11-29'));
        self::assertSame([$late, $silent, $soon], array_map(static fn (InvoiceId $i): string => $i->value, $due));
        self::assertCount(1, $this->reminders()->dueFor($tenant, new DateImmutable('2026-11-29'), 1));
        self::assertNotContains($draft, array_map(static fn (InvoiceId $i): string => $i->value, $due));
        self::assertNotContains($later, array_map(static fn (InvoiceId $i): string => $i->value, $due));
        self::assertNotContains($noDue, array_map(static fn (InvoiceId $i): string => $i->value, $due));

        $mails = count($this->st()->mails);
        $sent  = $this->reminders()->send($tenant, new InvoiceId($late));
        self::assertSame(2, $sent->step);
        self::assertSame(ReminderStatus::Sent, $sent->status);
        self::assertSame(1, $sent->recipientCount);
        $mail = $this->st()->mails[$mails];
        self::assertSame(['buyer@example.com'], $mail->recipients);
        self::assertStringStartsWith('Reminder: invoice F2026-', $mail->subject);
        self::assertStringContainsString('121.00 EUR outstanding', $mail->body);
        self::assertStringNotContainsString('Pay online', $mail->body);
        // A second sweep the same day: nothing (the step is recorded).
        self::assertNull($this->reminders()->send($tenant, new InvoiceId($late))->step);
        self::assertCount($mails + 1, $this->st()->mails);
        $detail = $this->reader()->get($late);
        self::assertSame(['send', 'reminder'], array_map(static fn (DeliveryView $d): string => $d->kind, array_reverse($detail->deliveries)));
        $reminders = $this->inner(InvoiceStoreInterface::class)->reminders($tenant, $late);
        self::assertCount(1, $reminders);
        self::assertSame(ReminderStatus::Sent, $reminders[0]->getStatus());
        self::assertSame('2026-11-28', $reminders[0]->getDueOn()->value);
        // No recipient: skipped, the step used, no mail.
        $skipped = $this->reminders()->send($tenant, new InvoiceId($silent));
        self::assertSame([1, ReminderStatus::Skipped, 0], [$skipped->step, $skipped->status, $skipped->recipientCount]);
        self::assertNull($this->reminders()->send($tenant, new InvoiceId($silent))->step);
        // The sender refuses: failed, the step used.
        $this->st()->failMail = true;
        $failed               = $this->reminders()->send($tenant, new InvoiceId($soon));
        self::assertSame([0, ReminderStatus::Failed], [$failed->step, $failed->status]);
        $this->st()->failMail = false;
        self::assertNull($this->reminders()->send($tenant, new InvoiceId($soon))->step);
        self::assertSame(ReminderStatus::Failed, $this->inner(InvoiceStoreInterface::class)->reminders($tenant, $soon)[0]->getStatus());
        self::assertSame([], $this->reminders()->dueFor($tenant, new DateImmutable('2026-11-29')));
        // A paid invoice is never reminded.
        self::assertNull($this->reminders()->send($tenant, new InvoiceId($paid))->step);
        // Next week the late invoice reaches its third (last) step after the due date.
        $this->clock()->modify('+7 days');
        self::assertSame(3, $this->reminders()->send($tenant, new InvoiceId($late))->step);
        $this->clock()->modify('+30 days');
        self::assertNull($this->reminders()->send($tenant, new InvoiceId($late))->step);
        // The audit (step and count only) and the events; the send count of the invoice did not move.
        $audit = array_values(array_filter($this->st()->audit, static fn (AuditEntry $e): bool => $e->action === 'invoice.reminder_sent'));
        self::assertSame([['step' => 2, 'recipients' => 1], ['step' => 3, 'recipients' => 1]], array_map(static fn (AuditEntry $e): array => $e->data, $audit));
        self::assertSame('system', $audit[0]->actor?->value);
        self::assertSame('scheduler', $audit[0]->channel);
        self::assertSame([2, 3], array_map(static fn (InvoiceReminderSent $e): int => $e->step, $events));
        $this->notAvailable(fn (): ReminderOutcome => $this->reminders()->send($tenant, new InvoiceId('0193a0b4-1111-7aaa-8bbb-123456789abc')));
        $this->st()->gate = false;
        $this->notAvailable(fn (): array => $this->reminders()->dueFor($tenant, new DateImmutable('2026-11-29')));
    }

    public function testTemplatesPayLinkAndTamperedDocument(): void
    {
        $this->c = $this->boot(['series' => ['provider' => TestSeriesProvider::class], 'payments' => ['link_provider' => 'test.pay_links']], static function (ContainerConfigurator $container, string $url): void {
            Host::standard()($container, $url);
            $container->services()->set('test.pay_links', TestPayLinks::class)->public();
        });
        $this->issuer();
        $id = $this->invoiceDue('2026-11-27');
        // The send of the invoice itself carried the Pay link too (the kit's line under the default body).
        self::assertStringContainsString('Pay online: https://pay.example.com/' . $id . '/12100', $this->st()->mails[0]->body);
        $this->enable(new ReminderSettings(true, 0, 7, 3, 'Still owed: {number}', "Owed {outstanding}.\n{pay_link}"));
        $this->reminders()->send(TenantRef::default(), new InvoiceId($id));
        $mail = $this->st()->mails[1];
        self::assertStringStartsWith('Still owed: F2026-', $mail->subject);
        self::assertSame("Owed 121.00 EUR.\nhttps://pay.example.com/" . $id . '/12100', $mail->body);
        $other = $this->invoiceDue('2026-11-27');
        $em    = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement('UPDATE nowo_invoice_document SET content = ? WHERE invoice_id = ?', ['%PDF-tampered', $other]);
        try {
            $this->reminders()->send(TenantRef::default(), new InvoiceId($other));
            self::fail('Tampered expected.');
        } catch (DocumentTamperedException) {
        }
        // The claim was rolled back with it: nothing recorded.
        self::assertSame([], $this->inner(InvoiceStoreInterface::class)->reminders(TenantRef::default(), $other));
    }

    public function testWithoutASender(): void
    {
        $this->kit(['mail' => ['sender' => null]]);
        $this->expectException(UnavailableException::class);
        $this->reminders()->send(TenantRef::default(), new InvoiceId('0193a0b4-1111-7aaa-8bbb-123456789abc'));
    }

    /**
     * An issued invoice due on `$due`, sent to its customer unless `$send` is false.
     */
    public function testCandidatesAreFilteredInTheQuery(): void
    {
        // ZPR-5: the store answers exactly the invoices with a step due (by due date), so invoices waiting for their
        // next interval never fill the page; the windows agree with nextStep() for every last step.
        $this->kit();
        $this->issuer();
        $today = new DateImmutable('2026-11-29');
        $em    = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $rows = [];
        foreach ([-25, -16, -10, -8, -7, -4, -2, -1, 0, 1, 2, 3, 5] as $n => $offset) {
            $due  = $today->plusDays($offset);
            $last = [null, 0, 1, 2, 3][$n % 5];
            $id   = $this->invoiceDue($due->value, false);
            $em->getConnection()->executeStatement('UPDATE nowo_invoice SET last_reminder_step = ? WHERE id = ?', [$last, $id]);
            $rows[$id] = [$last, $due];
        }
        $em->clear();
        $store = $this->inner(InvoiceStoreInterface::class);
        foreach ([new ReminderSettings(true, 2, 3, 4), new ReminderSettings(true, 0, 7, 3), new ReminderSettings(true, 3, 2, 1), new ReminderSettings(true, 0, 1, 12)] as $rules) {
            $expected = [];
            foreach ($rows as $id => [$last, $due]) {
                if ($rules->nextStep($last, $due, $today) !== null) {
                    $expected[] = $id;
                }
            }
            $found = array_map(static fn (Invoice $i): string => $i->getId(), $this->inner(TransactionRunnerInterface::class)->read(static fn (): array => $store->reminderCandidates(TenantRef::default(), $rules->dueWindows($today), 500)));
            self::assertSame($expected, $found);
            if ($expected !== []) {
                self::assertSame([$expected[0]], array_map(static fn (Invoice $i): string => $i->getId(), $store->reminderCandidates(TenantRef::default(), $rules->dueWindows($today), 1)));
            }
        }
        self::assertSame([], $store->reminderCandidates(TenantRef::default(), [], 10));
    }

    public function testStuckPendingReminders(): void
    {
        $this->kit();
        $this->issuer();
        $id = $this->invoiceDue('2026-11-20');
        $this->enable(new ReminderSettings(true));
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertSame(0, $this->reminders()->stuckCount(TenantRef::default()));
        // The process died after the claim: the row stays pending and is reported after the grace period, never re-sent.
        $this->st()->failMail = true;
        $this->reminders()->send(TenantRef::default(), new InvoiceId($id));
        $this->st()->failMail = false;
        $em->getConnection()->executeStatement("UPDATE nowo_invoice_reminder SET status = 'pending' WHERE invoice_id = ?", [$id]);
        self::assertSame(0, $this->reminders()->stuckCount(TenantRef::default()));
        $this->clock()->modify('+31 minutes');
        self::assertSame(1, $this->reminders()->stuckCount(TenantRef::default()));
        self::assertSame(0, $this->reminders()->stuckCount(TenantRef::default(), 60));
        self::assertSame(0, $this->reminders()->stuckCount(new TenantRef('other')));
        self::assertNull($this->reminders()->send(TenantRef::default(), new InvoiceId($id))->step);
        // Reported for a week only: one crash does not fail every later sweep.
        $this->clock()->modify('+8 days');
        self::assertSame(0, $this->reminders()->stuckCount(TenantRef::default()));
    }

    private function invoiceDue(?string $due, bool $send = true): string
    {
        $id = $this->draft(new DraftInput(customer: self::customer(), dueDate: $due === null ? null : new DateImmutable($due), lines: [new DraftLineInput('Work', 10_000, 10_000, 210_000)]));
        $this->issue($id);
        if ($send) {
            $this->delivery()->send($id, new SendInput(['buyer@example.com']));
        }

        return $id;
    }

    private function enable(ReminderSettings $rules): void
    {
        $view = $this->settings()->get();
        $this->settings()->update(new SettingsInput($view->retentionYears, null, null, $rules), $view->version);
        self::assertTrue($this->settings()->get()->reminders->equals($rules));
    }

    private function reminders(): InvoiceReminderServiceInterface
    {
        return $this->service($this->c, InvoiceReminderServiceInterface::class);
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
