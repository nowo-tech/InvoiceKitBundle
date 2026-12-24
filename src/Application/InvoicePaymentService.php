<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Access\SystemCaller;
use Nowo\InvoiceKitBundle\Application\Input\PaymentInput;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use Nowo\InvoiceKitBundle\Application\Support\Effects;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\PayLinks;
use Nowo\InvoiceKitBundle\Application\Support\PaymentRules;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentOrigin;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Event\InvoicePaid;
use Nowo\InvoiceKitBundle\Domain\Event\InvoicePaymentRecorded;
use Nowo\InvoiceKitBundle\Domain\Event\InvoicePaymentVoided;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoicePayment;
use Nowo\InvoiceKitBundle\Domain\Read\PaymentOutcome;
use Nowo\InvoiceKitBundle\Domain\Read\PaymentView;
use Nowo\InvoiceKitBundle\Domain\Tax\Rounding;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

use function abs;
use function preg_match;

/**
 * Payments and refunds (block D, FR-040, contract §9c; REQ-RUNTIME-003). One write unit per call:
 *
 * 1. `SELECT invoice … FOR UPDATE` and its re-read under the lock (the existing row: no shared or range lock, no
 *    locking read before the insert);
 * 2. the payment of the idempotency key, by a plain read: found ⇒ the same request answers the first payment
 *    (nothing written, no audit, no event), another request ⇒ 422 `IDEMP_002`;
 * 3. the version, the lifecycle, the currency and the amount rules on the locked row (`Invoice::recordPayment()`:
 *    above the outstanding amount ⇒ 422 `INV_017`, a refund beyond what was paid ⇒ 422 `INV_018`);
 * 4. the insert of the payment row, the invoice's paid / outstanding / status in the same transaction.
 *
 * Idempotency keys are unique per tenant **and origin** (a manual key never meets a gateway event's). The request hash
 * names the invoice, the amount, the method, the reference and the origin, and the date for manual payments only (a
 * gateway redelivery on another day still replays). Each payment keeps its EUR counter-value at the invoice's frozen
 * rate (the rate of the issue, as the invoice's own EUR amounts; never the rate of the payment day).
 *
 * Two calls with one key that race past step 2 meet on the key's unique row: the loser's unit is rolled back and it
 * answers the winner's payment (or `IDEMP_002`). Audit `invoice.payment_recorded` / `invoice.payment_voided` (payment
 * id, method, origin, kind; never an amount, a reference or card data); events after the commit. Stateless.
 */
final readonly class InvoicePaymentService implements InvoicePaymentServiceInterface
{
    /**
     * Wires the collaborators (`$systemActor`: the actor of the gateway calls).
     */
    public function __construct(
        private KitSupport $kit,
        private PayLinks $links = new PayLinks(),
        private string $systemActor = 'system',
    ) {
    }

    /**
     * A copy bound to another caller for one call (the API and MCP operations, the gateway).
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($this->kit->as($caller), $this->links, $this->systemActor);
    }

    /**
     * {@inheritDoc}
     */
    public function record(InvoiceId $invoice, PaymentInput $input, int $expectedVersion): PaymentOutcome
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);

        return $this->apply($context, $invoice->value, $input->amount, $input->paidOn, $input->method, $input->reference, $input->idempotencyKey, PaymentOrigin::Manual, $expectedVersion);
    }

    /**
     * {@inheritDoc}
     */
    public function markPaid(InvoiceId $invoice, DateImmutable $paidOn, PaymentMethod $method, int $expectedVersion, string $idempotencyKey, ?string $reference = null): PaymentOutcome
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);

        return $this->apply($context, $invoice->value, null, $paidOn, $method, $reference, $idempotencyKey, PaymentOrigin::Manual, $expectedVersion);
    }

    /**
     * {@inheritDoc}
     */
    public function recordFromGateway(TenantRef $tenant, InvoiceId $invoice, Money $amount, string $gateway, string $reference, string $idempotencyKey, ?DateImmutable $paidOn = null): PaymentOutcome
    {
        return $this->gateway($tenant, $invoice, $amount, false, $gateway, $reference, $idempotencyKey, $paidOn);
    }

    /**
     * {@inheritDoc}
     */
    public function refundFromGateway(TenantRef $tenant, InvoiceId $invoice, Money $amount, string $gateway, string $reference, string $idempotencyKey, ?DateImmutable $refundedOn = null): PaymentOutcome
    {
        return $this->gateway($tenant, $invoice, $amount, true, $gateway, $reference, $idempotencyKey, $refundedOn);
    }

    /**
     * {@inheritDoc}
     */
    public function void(string $paymentId, int $expectedVersion): PaymentOutcome
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $found   = InvoiceId::isValid($paymentId) ? $this->kit->runner->read(fn (): ?InvoicePayment => $this->kit->store->payment($context->tenant, $paymentId)) : null;
        if (!$found instanceof InvoicePayment) {
            throw new NotAvailableException();
        }

        return $this->kit->write($context, function (Effects $effects) use ($context, $found, $paymentId, $expectedVersion): PaymentOutcome { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $invoice = $this->kit->invoice($context, $found->getInvoiceId(), true);
            $payment = $this->kit->store->payment($context->tenant, $paymentId) ?? throw new NotAvailableException();
            if ($invoice->getVersion() !== $expectedVersion) {
                throw new ConflictException(ConflictException::STALE);
            }
            if (!$payment->isLive()) {
                throw new ConflictException(ConflictException::STATE);
            }
            $before = $invoice->getPaymentStatus();
            try {
                $invoice->reversePayment($payment->getAmountMinor(), $context->now);
                $payment->void($context->actor->value, $context->now);
            } catch (InvoiceLockedException $e) {
                throw new ConflictException(ConflictException::STATE, null, $e);
            }
            $this->kit->audit($effects, $context, 'invoice.payment_voided', $invoice->getId(), $invoice->getNumber(), ['payment' => $payment->getId(), 'method' => $payment->getMethod()->value, 'origin' => $payment->getOrigin()->value, 'kind' => $payment->getAmountMinor() < 0 ? 'refund' : 'payment']);
            $effects->event(new InvoicePaymentVoided($context->tenant, $context->actor, $context->now, $invoice->getId(), $payment->getId(), $invoice->getPaymentStatus()));
            // Voiding a refund can bring the invoice back to paid.
            if ($invoice->getPaymentStatus() === PaymentStatus::Paid && $before !== PaymentStatus::Paid) {
                $effects->event(new InvoicePaid($context->tenant, $context->actor, $context->now, $invoice->getId()));
            }

            return self::outcome($invoice, $payment, false);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function list(InvoiceId $invoice): array
    {
        $context = $this->kit->access->context(InvoicePermission::View, InvoicePermission::AmountsView);

        return $this->kit->runner->read(function () use ($context, $invoice): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $this->kit->invoice($context, $invoice->value);
            $views = [];
            foreach ($this->kit->store->payments($context->tenant, $invoice->value) as $payment) {
                $views[] = self::view($payment);
            }

            return $views;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function payLink(InvoiceId $invoice): ?string
    {
        $context = $this->kit->access->context(InvoicePermission::View, InvoicePermission::AmountsView);
        $row     = $this->kit->runner->read(fn (): Invoice => $this->kit->invoice($context, $invoice->value));

        return $this->links->of($context->tenant, $row);
    }

    /**
     * The view of a payment row.
     */
    public static function view(InvoicePayment $payment): PaymentView
    {
        $currency = Currency::of($payment->getCurrency());
        $eur      = $payment->getAmountEurMinor();

        return new PaymentView($payment->getId(), $payment->getInvoiceId(), $payment->getPaidOn(), new Money($payment->getAmountMinor(), $currency), $eur === null ? null : new Money($eur, Currency::of('EUR')), $payment->getMethod(), $payment->getReference(), $payment->getActorId(), $payment->getOrigin(), $payment->getCreatedAt(), $payment->getVoidedAt(), $payment->getVoidedBy());
    }

    /**
     * A gateway payment (`$refund` false) or refund of `$amount` (> 0), as the system actor of the explicit tenant.
     *
     * @throws ConflictException|InvalidInputException|NotAvailableException
     */
    private function gateway(TenantRef $tenant, InvoiceId $invoice, Money $amount, bool $refund, string $gateway, string $reference, string $key, ?DateImmutable $date): PaymentOutcome
    {
        if (preg_match(PaymentRules::GATEWAY, $gateway) !== 1) {
            throw InvalidInputException::field('gateway', 'error.payment_gateway');
        }
        if (!PaymentRules::isReference($reference, 100)) {
            throw InvalidInputException::field('reference', 'error.payment_reference');
        }
        $self    = $this->as(new SystemCaller($tenant, new ActorRef($this->systemActor)));
        $context = $self->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        if ($amount->minor <= 0) {
            throw InvalidInputException::field('amount', 'error.payment_amount');
        }

        return $self->apply($context, $invoice->value, $refund ? new Money(-$amount->minor, $amount->currency) : $amount, $date ?? $context->today(), PaymentMethod::Gateway, $gateway . ':' . $reference, $key, PaymentOrigin::Gateway, null);
    }

    /**
     * One payment write (null `$amount`: the whole outstanding amount, *Mark as paid*; null `$expectedVersion`: the
     * gateway, no version).
     *
     * @throws ConflictException|InvalidInputException|NotAvailableException
     */
    private function apply(InvoiceContext $context, string $invoiceId, ?Money $amount, DateImmutable $paidOn, PaymentMethod $method, ?string $reference, string $key, PaymentOrigin $origin, ?int $expectedVersion): PaymentOutcome
    {
        $errors = [];
        if (preg_match(PaymentRules::KEY, $key) !== 1) {
            $errors['idempotency_key'] = 'error.idempotency_key';
        }
        if ($amount instanceof Money && ($amount->minor === 0 || abs($amount->minor) > PaymentRules::MAX_AMOUNT)) {
            $errors['amount'] = 'error.payment_amount';
        }
        if ($paidOn->compare($context->today()) > 0) {
            $errors['paid_on'] = 'error.payment_date';
        }
        if ($reference !== null && !PaymentRules::isReference($reference)) {
            $errors['reference'] = PaymentRules::hasCardNumber($reference) ? 'error.payment_reference_card' : 'error.payment_reference';
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
        // A gateway's redelivery may come on another day: its date is not part of the request (the event's reference is).
        $hash = PaymentRules::requestHash([$invoiceId, $amount instanceof Money ? $amount->minor . ' ' . $amount->currency->code : 'outstanding', $origin === PaymentOrigin::Gateway ? '' : $paidOn->value, $method->value, $reference ?? '', $origin->value]);
        try {
            return $this->kit->write($context, function (Effects $effects) use ($context, $invoiceId, $amount, $paidOn, $method, $reference, $key, $origin, $expectedVersion, $hash): PaymentOutcome { // @igor-ignore - the runner calls this closure at once and keeps nothing
                // The existing invoice row first, locked and re-read; then the key by a plain read.
                $invoice = $this->kit->invoice($context, $invoiceId, true);
                $first   = $this->kit->store->paymentByKey($context->tenant, $origin, $key);
                if ($first instanceof InvoicePayment) {
                    return self::replay($invoice, $first, $hash);
                }
                if ($expectedVersion !== null && $invoice->getVersion() !== $expectedVersion) {
                    throw new ConflictException(ConflictException::STALE);
                }
                $issued = $invoice->getIssueDate();
                if ($issued instanceof DateImmutable && $paidOn->compare($issued) < 0) {
                    throw InvalidInputException::field('paid_on', 'error.payment_date_before_issue');
                }
                if ($amount instanceof Money && $amount->currency->code !== $invoice->getCurrency()) {
                    throw InvalidInputException::field('amount', 'error.payment_currency');
                }
                // Mark as paid: a payment of the outstanding amount, only while the invoice can be paid.
                if (!$amount instanceof Money && !$invoice->allows(InvoiceAction::Pay)) {
                    throw new ConflictException(ConflictException::STATE);
                }
                $minor = $amount instanceof Money ? $amount->minor : $invoice->getOutstandingMinor();
                if ($minor <= 0 && !$amount instanceof Money) {
                    throw InvalidInputException::field('amount', 'error.nothing_outstanding', InvalidInputException::OVERPAYMENT);
                }
                $before = $invoice->getPaymentStatus();
                try {
                    $invoice->recordPayment($minor, $context->now);
                } catch (InvoiceLockedException $e) {
                    throw new ConflictException(ConflictException::STATE, null, $e);
                }
                $rate    = $invoice->getRate();
                $eur     = $rate instanceof ExchangeRate ? Rounding::mulDiv($minor, 10 ** (8 - $invoice->getCurrencyExponent()), $rate->perEurE6) : null;
                $payment = new InvoicePayment($this->kit->ids->next(), $context->tenant->value, $invoiceId, $paidOn, $minor, $invoice->getCurrency(), $eur, $method, $reference, $context->actor->value, $origin, $key, $hash, $context->now);
                $this->kit->store->add($payment); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
                $status = $invoice->getPaymentStatus();
                $this->kit->audit($effects, $context, 'invoice.payment_recorded', $invoiceId, $invoice->getNumber(), ['payment' => $payment->getId(), 'method' => $method->value, 'origin' => $origin->value, 'kind' => $minor < 0 ? 'refund' : 'payment']);
                $effects->event(new InvoicePaymentRecorded($context->tenant, $context->actor, $context->now, $invoiceId, $payment->getId(), new Money($minor, Currency::of($invoice->getCurrency())), $method, $origin, $status));
                if ($status === PaymentStatus::Paid && $before !== PaymentStatus::Paid) {
                    $effects->event(new InvoicePaid($context->tenant, $context->actor, $context->now, $invoiceId));
                }

                return self::outcome($invoice, $payment, false);
            });
        } catch (DuplicateRowException $e) {
            // A call with the same key committed between this unit's read of the key and its insert: its payment is the
            // answer (or IDEMP_002 for another request).
            /** @var array{0: Invoice, 1: ?InvoicePayment} $read */
            $read            = $this->kit->runner->read(fn (): array => [$this->kit->invoice($context, $invoiceId), $this->kit->store->paymentByKey($context->tenant, $origin, $key)]);
            [$invoice, $won] = $read;

            return $won instanceof InvoicePayment ? self::replay($invoice, $won, $hash) : throw $e;
        }
    }

    /**
     * The answer to a replayed key: the first payment when it answered the same request (the hash names the invoice),
     * else 422 `IDEMP_002`.
     *
     * @throws InvalidInputException
     */
    private static function replay(Invoice $invoice, InvoicePayment $first, string $hash): PaymentOutcome
    {
        if ($first->getRequestHash() !== $hash) {
            throw InvalidInputException::field('idempotency_key', 'error.idempotency_key_reused', InvalidInputException::IDEMPOTENCY_MISMATCH);
        }

        return self::outcome($invoice, $first, true);
    }

    private static function outcome(Invoice $invoice, InvoicePayment $payment, bool $replayed): PaymentOutcome
    {
        $currency = Currency::of($invoice->getCurrency());

        return new PaymentOutcome(self::view($payment), $invoice->getPaymentStatus(), new Money($invoice->getPaidMinor(), $currency), new Money($invoice->getOutstandingMinor(), $currency), $invoice->getVersion(), $replayed);
    }
}
