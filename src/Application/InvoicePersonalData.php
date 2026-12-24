<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use DateTimeZone;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceDelivery;
use Nowo\InvoiceKitBundle\Domain\Model\InvoicePayment;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Domain\Value\Text;
use Psr\Clock\ClockInterface;

use function array_map;
use function in_array;
use function mb_strtolower;

use const DATE_ATOM;

/**
 * GDPR export and erasure (FR-016, contract §19) for the host's own flows. A subject is matched by its customer
 * reference, e-mails (snapshot e-mail and delivery recipients) or tax ids. Issued invoices are kept (legal obligation):
 * erasure deletes the subject's drafts, forgets the customer reference on its issued invoices and redacts its e-mails
 * from the delivery recipients. Actors (the host's people) are exported and pseudonymised. Stateless.
 */
final readonly class InvoicePersonalData implements InvoicePersonalDataInterface
{
    /** What replaces an erased recipient. */
    public const REDACTED = '[redacted]';

    /**
     * Wires the collaborators.
     */
    public function __construct(private InvoiceStoreInterface $store, private TransactionRunnerInterface $runner, private ClockInterface $clock)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function export(TenantRef $tenant, ?CustomerRef $customer, array $emails = [], array $taxIds = []): array
    {
        $emails = $this->emails($emails);
        $keys   = array_map(static fn (string $taxId): string => TaxId::keyOf($taxId), $taxIds);

        return $this->runner->read(function () use ($tenant, $customer, $emails, $keys): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $out = [];
            $ids = [];
            foreach ($this->store->forSubject($tenant, $customer, $emails, $keys) as $invoice) {
                $ids[$invoice->getId()] = true;
                $email                  = $invoice->getCustomer()?->email;
                // The snapshot's key as written now, not the stored one: a 0.1.0 row keeps the plain lower-cased key (audit ZEX-I2).
                $own   = $email === null ? $emails : [...$emails, Text::emailKey($email)];
                $out[] = $this->invoice($invoice) + [
                    'deliveries' => array_map(fn (InvoiceDelivery $delivery): array => $this->delivery($delivery, $own), $this->store->deliveries($tenant, $invoice->getId())),
                    // Block D: the subject's payments (a reference often names the payer).
                    'payments' => array_map(static fn (InvoicePayment $payment): array => ['id' => $payment->getId(), 'paid_on' => $payment->getPaidOn()->value, 'amount' => $payment->getAmountMinor(), 'currency' => $payment->getCurrency(), 'method' => $payment->getMethod()->value, 'reference' => $payment->getReference(), 'voided' => $payment->getVoidedAt()?->format(DATE_ATOM)], $this->store->payments($tenant, $invoice->getId())),
                ];
            }
            foreach ($this->store->deliveriesTo($tenant, $emails) as $delivery) {
                if (!isset($ids[$delivery->getInvoiceId()])) {
                    $out[] = ['id' => $delivery->getInvoiceId(), 'deliveries' => [$this->delivery($delivery, $emails)]];
                }
            }

            return $out;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function onErasure(TenantRef $tenant, ?CustomerRef $customer, array $emails = [], array $taxIds = []): array
    {
        $emails = $this->emails($emails);
        $keys   = array_map(static fn (string $taxId): string => TaxId::keyOf($taxId), $taxIds);

        return $this->runner->write(function () use ($tenant, $customer, $emails, $keys): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $now      = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $deleted  = 0;
            $kept     = 0;
            $redacted = 0;
            foreach ($this->store->forSubject($tenant, $customer, $emails, $keys) as $invoice) {
                if ($invoice->getLifecycle() === Lifecycle::Draft) {
                    $this->store->deleteLines($tenant, $invoice->getId());
                    $this->store->remove($invoice); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
                    ++$deleted;
                    continue;
                }
                $ref = $invoice->getCustomerRef();
                if ($customer instanceof CustomerRef && $ref instanceof CustomerRef && $ref->type === $customer->type && $ref->id === $customer->id) {
                    $invoice->forgetCustomerRef($now);
                }
                ++$kept;
            }
            foreach ($this->store->deliveriesTo($tenant, $emails) as $delivery) {
                if ($delivery->redactRecipients($emails, self::REDACTED, $now)) {
                    ++$redacted;
                }
            }

            return ['drafts_deleted' => $deleted, 'issued_kept' => $kept, 'deliveries_redacted' => $redacted];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function exportActor(TenantRef $tenant, string $actorId): array
    {
        return $this->runner->read(function () use ($tenant, $actorId): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $found = $this->store->byActor($tenant, $actorId);
            $out   = [];
            foreach ($found['invoices'] as $invoice) {
                $out[] = ['id' => $invoice->getId(), 'number' => $invoice->getNumber(), 'created' => $invoice->getCreatedBy() === $actorId ? $invoice->getCreatedAt()->format(DATE_ATOM) : null, 'issued' => $invoice->getIssuedBy() === $actorId ? $invoice->getIssuedAt()?->format(DATE_ATOM) : null];
            }
            foreach ($found['deliveries'] as $delivery) {
                $out[] = ['id' => $delivery->getInvoiceId(), 'sent' => $delivery->getSentAt()->format(DATE_ATOM)];
            }
            foreach ($found['payments'] as $payment) {
                $out[] = ['id' => $payment->getInvoiceId(), 'payment' => $payment->getId(), 'recorded' => $payment->getActorId() === $actorId ? $payment->getCreatedAt()->format(DATE_ATOM) : null, 'voided' => $payment->getVoidedBy() === $actorId ? $payment->getVoidedAt()?->format(DATE_ATOM) : null];
            }

            return $out;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function onActorErasure(TenantRef $tenant, string $actorId, string $pseudonym): int
    {
        return $this->runner->write(fn (): int => $this->store->replaceActor($tenant, $actorId, $pseudonym));
    }

    /**
     * The export of one invoice.
     *
     * @return array<string, mixed>
     */
    private function invoice(Invoice $invoice): array
    {
        $snapshot = $invoice->getCustomer();

        return [
            'id'         => $invoice->getId(),
            'lifecycle'  => $invoice->getLifecycle()->value,
            'number'     => $invoice->getNumber(),
            'issue_date' => $invoice->getIssueDate()?->value,
            'currency'   => $invoice->getCurrency(),
            'total'      => $invoice->getTotalMinor(),
            'customer'   => $snapshot instanceof CustomerSnapshot ? ['name' => $snapshot->legalName, 'tax_id' => $snapshot->taxId?->value, 'email' => $snapshot->email, 'country' => $snapshot->address->country, 'city' => $snapshot->address->city, 'postal_code' => $snapshot->address->postalCode, 'address_line1' => $snapshot->address->line1, 'address_line2' => $snapshot->address->line2] : null,
        ];
    }

    /**
     * The export of one send: only the subject's own addresses (`$emails`, lower-cased), and how many others received
     * it (data minimisation: another recipient's address is not the subject's data).
     *
     * @param list<string> $emails
     *
     * @return array{sent_at: string, recipients: list<string>, other_recipients: int}
     */
    private function delivery(InvoiceDelivery $delivery, array $emails): array
    {
        $own    = [];
        $others = 0;
        foreach ($delivery->getRecipients() as $recipient) {
            if (in_array(Text::emailKey($recipient), $emails, true)) {
                $own[] = $recipient;
            } else {
                ++$others;
            }
        }

        return ['sent_at' => $delivery->getSentAt()->format(DATE_ATOM), 'recipients' => $own, 'other_recipients' => $others];
    }

    /**
     * The e-mail keys ({@see Text::emailKey()}: NFC, lower case), without duplicates, plus the plain lower-cased form
     * where it differs: the key 0.1.0 stored (not normalised), so a snapshot it stored is still found with the same
     * spelling.
     *
     * @param list<string> $emails
     *
     * @return list<string>
     */
    private function emails(array $emails): array
    {
        $out = [];
        foreach ($emails as $email) {
            foreach ([Text::emailKey($email), mb_strtolower($email, 'UTF-8')] as $key) {
                if (!in_array($key, $out, true)) {
                    $out[] = $key;
                }
            }
        }

        return $out;
    }
}
