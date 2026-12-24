<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceRateLimiterInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceTextsInterface;
use Nowo\InvoiceKitBundle\Application\Support\Effects;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\MailTokens;
use Nowo\InvoiceKitBundle\Application\Support\PayLinks;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceSent;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceDelivery;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceSettings;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceMailSenderInterface;
use Nowo\InvoiceKitBundle\Domain\Read\DeliveryOutcome;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DocumentHash;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceOutgoingMail;
use Nowo\InvoiceKitBundle\Domain\Value\Text;
use Nowo\TransactionContract\ConcurrencyConflict;
use Throwable;

use function array_unique;
use function array_values;
use function count;
use function in_array;
use function preg_replace;

/**
 * Sends an issued invoice (FR-012, contract §10): a claim unit locks the invoice, checks the state and the stored PDF
 * (its hash re-checked) and builds the e-mail (the tenant's template, else the kit's translated default, tokens
 * `{number}`, `{customer}`, `{total}`, `{due_date}`, `{issuer}`, since block D `{outstanding}` and `{pay_link}`, the
 * host's *Pay* link asked before the unit); the mail goes out after the commit; a record unit
 * stores the delivery only when the sender accepted it (a failure records nothing; sending again is safe). Stateless.
 */
final readonly class DeliveryService implements DeliveryServiceInterface
{
    /**
     * Wires the collaborators (`$sender` null: sending is unavailable, 503 `INV_009`).
     */
    public function __construct(
        private KitSupport $kit,
        private InvoiceDocumentStoreInterface $documents,
        private InvoiceTextsInterface $texts,
        private ?InvoiceMailSenderInterface $sender = null,
        private int $retryAfter = 2,
        private PayLinks $links = new PayLinks(),
    ) {
    }

    /**
     * A copy bound to another caller for one call.
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($this->kit->as($caller), $this->documents, $this->texts, $this->sender, $this->retryAfter, $this->links);
    }

    /**
     * {@inheritDoc}
     */
    public function canSend(): bool
    {
        return $this->sender instanceof InvoiceMailSenderInterface;
    }

    /**
     * {@inheritDoc}
     */
    public function send(string $invoiceId, SendInput $input): DeliveryOutcome
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $sender  = $this->sender ?? throw new UnavailableException();
        $this->check($input);
        $this->kit->limit($context, InvoiceRateLimiterInterface::SEND);
        $recipients = array_values(array_unique($input->recipients));
        // The host's Pay link (block D3) is asked before the unit, never under the lock.
        $link = $this->links->enabled() ? $this->links->of($context->tenant, $this->kit->runner->read(fn (): Invoice => $this->kit->invoice($context, $invoiceId))) : null;
        /** @var InvoiceOutgoingMail $mail */
        $mail = $this->kit->write($context, function () use ($context, $invoiceId, $input, $recipients, $link): InvoiceOutgoingMail { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $invoice = $this->kit->invoice($context, $invoiceId, true);
            if (!$invoice->allows(InvoiceAction::Send)) {
                throw new ConflictException(ConflictException::STATE);
            }
            if ($invoice->getPdfStatus() !== PdfStatus::Stored || $invoice->getDocumentHash() === null) {
                throw new ConflictException(ConflictException::PDF_NOT_READY, $this->retryAfter);
            }
            $bytes = $this->documents->get($context->tenant, $invoiceId);
            if ($bytes === null || !(new DocumentHash($invoice->getDocumentHash()))->matches($bytes)) {
                throw new DocumentTamperedException();
            }
            $issuer   = $invoice->getIssuerSnapshot() ?? [];
            $locale   = $input->locale ?? $invoice->getCustomer()->locale ?? $invoice->getLocale();
            $settings = $this->kit->store->settings($context->tenant);
            $number   = (string) $invoice->getNumber();
            $tokens   = MailTokens::of($invoice, $link);
            $subject  = $input->subject ?? ($settings instanceof InvoiceSettings ? $settings->getMailSubject() : null) ?? $this->texts->translate('mail.subject', [], $locale);
            $body     = $input->body ?? ($settings instanceof InvoiceSettings ? $settings->getMailBody() : null) ?? $this->texts->translate('mail.body', [], $locale);

            return new InvoiceOutgoingMail($context->tenant, $invoiceId, $number, $recipients, MailTokens::subject($subject, $tokens), MailTokens::body($body, $tokens, $this->texts, $locale), $locale, preg_replace('/[^A-Za-z0-9._-]/', '_', $number) . '.pdf', $bytes, $issuer['email'] ?? null, $issuer['trade_name'] ?? $issuer['legal_name'] ?? null);
        });
        try {
            $ref = $sender->send($mail);
        } catch (Throwable $e) {
            throw new UnavailableException(UnavailableException::SENDING, $e);
        }
        try {
            $this->kit->write($context, function (Effects $effects) use ($context, $invoiceId, $recipients, $ref, $mail): void { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $invoice = $this->kit->invoice($context, $invoiceId, true);
                $invoice->recordDelivery($context->now);
                $this->kit->store->add(new InvoiceDelivery($this->kit->ids->next(), $context->tenant->value, $invoiceId, 'send', $recipients, $context->now, $context->actor->value, $ref->reference)); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
                $this->kit->audit($effects, $context, 'invoice.sent', $invoiceId, $mail->number, ['recipients' => count($recipients)]);
                $effects->event(new InvoiceSent($context->tenant, $context->actor, $context->now, $invoiceId, count($recipients)));
            });
        } catch (ConcurrencyConflict $e) {
            // The mail already left: a retry would send it again (at-least-once delivery, contract §10). Answer
            // "committed" (CONFLICT_002), never a retryable CONFLICT_001.
            throw new ConcurrencyConflict($e->attempts, $e->kind, null, $e, true);
        }

        return new DeliveryOutcome($invoiceId, $mail->number, count($recipients), $ref->reference);
    }

    /**
     * @throws InvalidInputException
     */
    private function check(SendInput $input): void
    {
        $errors = [];
        if ($input->recipients === [] || count($input->recipients) > 10) {
            $errors['recipients'] = 'error.recipients';
        }
        foreach ($input->recipients as $recipient) {
            if (!Text::isEmail($recipient)) {
                $errors['recipients'] = 'error.recipients';
            }
        }
        if ($input->subject !== null && !Text::isLine($input->subject, 200)) {
            $errors['subject'] = 'error.subject';
        }
        if ($input->body !== null && !Text::isText($input->body, 10000)) {
            $errors['body'] = 'error.text';
        }
        if ($input->locale !== null && !in_array($input->locale, CustomerSnapshot::LOCALES, true)) {
            $errors['locale'] = 'error.locale';
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
    }
}
