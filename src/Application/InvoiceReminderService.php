<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Application\Access\SystemCaller;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceTextsInterface;
use Nowo\InvoiceKitBundle\Application\Support\Effects;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\MailTokens;
use Nowo\InvoiceKitBundle\Application\Support\PayLinks;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\ReminderStatus;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceReminderSent;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceDelivery;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceReminder;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceSettings;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceMailSenderInterface;
use Nowo\InvoiceKitBundle\Domain\Read\ReminderOutcome;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\DocumentHash;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceOutgoingMail;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Throwable;

use function count;
use function max;
use function min;
use function preg_replace;

/**
 * Payment reminders (block D2, FR-041, contract §10b; REQ-RUNTIME-003). `send()` runs:
 *
 * 1. the *Pay* link (block D3) by a plain read, outside every unit;
 * 2. a claim unit: `SELECT invoice … FOR UPDATE` and its re-read, the step due now re-computed on the locked row
 *    ({@see ReminderSettings::nextStep()}), the reminder row inserted (`pending`, or `skipped` without recipients) and
 *    the invoice's last step moved: the claim commits **before** the mail is handed over, so a retried or concurrent
 *    sweep never sends a step twice (the unique `(tenant, invoice, step)` row is the backstop);
 * 3. the mail, after the commit (the stored PDF attached, its hash re-checked under the lock);
 * 4. a record unit: the reminder `sent` (with the sender's reference) and a delivery row of kind `reminder` (the send
 *    count does not move), or `failed` when the sender refused it (the step stays used: no second reminder for it).
 *
 * Audit `invoice.reminder_sent` (step, recipients count). Stateless; the caller is a {@see SystemCaller} per call.
 */
final readonly class InvoiceReminderService implements InvoiceReminderServiceInterface
{
    /** How many days a stuck `pending` reminder keeps being reported (one crash does not fail every sweep for ever). */
    public const STUCK_DAYS = 7;

    /**
     * Wires the collaborators (`$sender` null: reminders are unavailable; `$systemActor`: the actor of the sweep).
     */
    public function __construct(
        private KitSupport $kit,
        private InvoiceDocumentStoreInterface $documents,
        private InvoiceTextsInterface $texts,
        private ?InvoiceMailSenderInterface $sender = null,
        private PayLinks $links = new PayLinks(),
        private string $systemActor = 'system',
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function dueFor(TenantRef $tenant, DateImmutable $today, int $limit = 100): array
    {
        $kit      = $this->kit($tenant);
        $context  = $kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $limit    = max(1, min(500, $limit));
        $settings = $kit->runner->read(static fn (): ?InvoiceSettings => $kit->store->settings($context->tenant));
        $rules    = $settings instanceof InvoiceSettings ? $settings->getReminders() : new ReminderSettings();
        if (!$rules->enabled) {
            return [];
        }
        $due = [];
        foreach ($kit->runner->read(static fn (): array => $kit->store->reminderCandidates($context->tenant, $rules->dueWindows($today), $limit)) as $invoice) {
            if (self::stepFor($rules, $invoice, $today) !== null) {
                $due[] = new InvoiceId($invoice->getId());
            }
        }

        return $due;
    }

    /**
     * {@inheritDoc}
     */
    public function stuckCount(TenantRef $tenant, int $minutes = 30): int
    {
        $kit     = $this->kit($tenant);
        $context = $kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $before  = $context->now->modify('-' . max(1, min(10_080, $minutes)) . ' minutes');
        $from    = $before->modify('-' . self::STUCK_DAYS . ' days');

        return $kit->runner->read(static fn (): int => $kit->store->stuckReminders($context->tenant, $from, $before));
    }

    /**
     * {@inheritDoc}
     */
    public function send(TenantRef $tenant, InvoiceId $invoice): ReminderOutcome
    {
        $kit     = $this->kit($tenant);
        $context = $kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $sender  = $this->sender ?? throw new UnavailableException();
        $id      = $invoice->value;
        $link    = $this->links->enabled() ? $this->links->of($context->tenant, $kit->runner->read(static fn (): Invoice => $kit->invoice($context, $id))) : null;
        try {
            /** @var array{0: ReminderOutcome, 1: ?InvoiceOutgoingMail, 2: ?string} $claim */
            $claim = $kit->write($context, function () use ($kit, $context, $id, $link): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $row      = $kit->invoice($context, $id, true);
                $settings = $kit->store->settings($context->tenant);
                $rules    = $settings instanceof InvoiceSettings ? $settings->getReminders() : new ReminderSettings();
                $step     = self::stepFor($rules, $row, $context->today());
                $hash     = $row->getDocumentHash();
                if ($step === null || $hash === null) {
                    return [new ReminderOutcome($id), null, null];
                }
                $recipients = self::recipients($kit->store->deliveries($context->tenant, $id));
                $reminder   = new InvoiceReminder($kit->ids->next(), $context->tenant->value, $id, $step, $rules->dueOn($step, $row->getDueDate() ?? $context->today()), $recipients === [] ? ReminderStatus::Skipped : ReminderStatus::Pending, count($recipients), $context->now);
                $kit->store->add($reminder); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
                $row->markReminded($step, $context->now);
                if ($recipients === []) {
                    return [new ReminderOutcome($id, $step, ReminderStatus::Skipped), null, null];
                }
                $bytes = $this->documents->get($context->tenant, $id);
                if ($bytes === null || !(new DocumentHash($hash))->matches($bytes)) {
                    throw new DocumentTamperedException();
                }
                $issuer  = $row->getIssuerSnapshot() ?? [];
                $locale  = $row->getCustomer()->locale ?? $row->getLocale();
                $tokens  = MailTokens::of($row, $link);
                $subject = $rules->subject ?? $this->texts->translate('mail.reminder_subject', [], $locale);
                $body    = $rules->body ?? $this->texts->translate('mail.reminder_body', [], $locale);
                $number  = (string) $row->getNumber();
                $mail    = new InvoiceOutgoingMail($context->tenant, $id, $number, $recipients, MailTokens::subject($subject, $tokens), MailTokens::body($body, $tokens, $this->texts, $locale), $locale, preg_replace('/[^A-Za-z0-9._-]/', '_', $number) . '.pdf', $bytes, $issuer['email'] ?? null, $issuer['trade_name'] ?? $issuer['legal_name'] ?? null);

                return [new ReminderOutcome($id, $step, ReminderStatus::Pending, count($recipients)), $mail, $reminder->getId()];
            });
        } catch (DuplicateRowException) {
            // Another sweep claimed this step first (the unique row): nothing to send here.
            return new ReminderOutcome($id);
        }
        [$outcome, $mail, $reminderId] = $claim;
        if (!$mail instanceof InvoiceOutgoingMail || $reminderId === null) {
            return $outcome;
        }
        try {
            $ref = $sender->send($mail)->reference;
        } catch (Throwable) {
            $ref = null;
        }
        try {
            $kit->write($context, static function (Effects $effects) use ($kit, $context, $id, $reminderId, $ref, $mail, $outcome): void { // @igor-ignore - the runner calls this closure at once and keeps nothing
                foreach ($kit->store->reminders($context->tenant, $id) as $reminder) {
                    if ($reminder->getId() === $reminderId) {
                        $reminder->complete($ref, $context->now);
                    }
                }
                if ($ref === null) {
                    return;
                }
                $kit->store->add(new InvoiceDelivery($kit->ids->next(), $context->tenant->value, $id, 'reminder', $mail->recipients, $context->now, $context->actor->value, $ref)); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
                $kit->audit($effects, $context, 'invoice.reminder_sent', $id, $mail->number, ['step' => (int) $outcome->step, 'recipients' => $outcome->recipientCount]);
                $effects->event(new InvoiceReminderSent($context->tenant, $context->actor, $context->now, $id, (int) $outcome->step, $outcome->recipientCount));
            });
        } catch (ConcurrencyConflict $e) {
            // The mail already left (or was refused): never a retryable answer, the step is used (CONFLICT_002).
            throw new ConcurrencyConflict($e->attempts, $e->kind, null, $e, true);
        }

        return new ReminderOutcome($id, $outcome->step, $ref === null ? ReminderStatus::Failed : ReminderStatus::Sent, $outcome->recipientCount);
    }

    /**
     * The step due on `$today` for an invoice, or null: not payable, nothing outstanding, no due date, no stored PDF,
     * redacted, or no step reached.
     */
    private static function stepFor(ReminderSettings $rules, Invoice $invoice, DateImmutable $today): ?int
    {
        $due = $invoice->getDueDate();
        if (!$due instanceof DateImmutable || !$invoice->allows(InvoiceAction::Pay) || $invoice->getOutstandingMinor() <= 0 || $invoice->getPdfStatus() !== PdfStatus::Stored || $invoice->getRedactedAt() instanceof DateTimeImmutable) {
            return null;
        }

        return $rules->nextStep($invoice->getLastReminderStep(), $due, $today);
    }

    /**
     * The recipients of the invoice's last delivery that was not redacted (newest first in `$deliveries`).
     *
     * @param list<InvoiceDelivery> $deliveries
     *
     * @return list<string>
     */
    private static function recipients(array $deliveries): array
    {
        foreach ($deliveries as $delivery) {
            if ($delivery->getRedactedAt() === null) {
                return $delivery->getRecipients();
            }
        }

        return [];
    }

    private function kit(TenantRef $tenant): KitSupport
    {
        return $this->kit->as(new SystemCaller($tenant, new ActorRef($this->systemActor), 'scheduler'));
    }
}
