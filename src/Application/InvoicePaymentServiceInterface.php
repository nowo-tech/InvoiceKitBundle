<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Input\PaymentInput;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Read\PaymentOutcome;
use Nowo\InvoiceKitBundle\Domain\Read\PaymentView;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * Payments and refunds of issued invoices (block D, FR-040; contract §9c). Every write locks the invoice's row and
 * re-reads it under the lock, then records the payment and moves the paid amount, the outstanding amount and the
 * payment status in the same transaction; each write carries an idempotency key (unique per tenant and origin) and a replay of the
 * same request answers the first payment without writing anything. Writes need `issue` + `amounts_view`, reads `view`
 * + `amounts_view`; `recordFromGateway()` / `refundFromGateway()` are the host's webhook doors (explicit tenant, system actor, no person).
 */
interface InvoicePaymentServiceInterface
{
    /**
     * Records a payment (amount > 0) or a refund (amount < 0) of an invoice at `$expectedVersion`.
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException INV_001 stale, INV_002 no payment in this state (a draft, a rectifying invoice, a pro-forma; a payment on a voided invoice)
     * @throws InvalidInputException INPUT_001, INV_017 above the outstanding amount, INV_018 a refund beyond what was paid, IDEMP_002 the key used for another request
     */
    public function record(InvoiceId $invoice, PaymentInput $input, int $expectedVersion): PaymentOutcome;

    /**
     * *Mark as paid*: one payment of the whole outstanding amount.
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException INV_001, INV_002
     * @throws InvalidInputException INPUT_001, INV_017 nothing outstanding, IDEMP_002
     */
    public function markPaid(InvoiceId $invoice, DateImmutable $paidOn, PaymentMethod $method, int $expectedVersion, string $idempotencyKey, ?string $reference = null): PaymentOutcome;

    /**
     * Voids a payment or a refund recorded by mistake (the row stays, marked voided; the invoice's amounts move back).
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws ConflictException INV_001, INV_002 already voided or no payment change in this state
     * @throws InvalidInputException INV_018 voiding it would leave less than nothing paid (void the refunds first)
     */
    public function void(string $paymentId, int $expectedVersion): PaymentOutcome;

    /**
     * The payments and refunds of an invoice, oldest first (voided ones included).
     *
     * @throws AccessDeniedException|NotAvailableException
     *
     * @return list<PaymentView>
     */
    public function list(InvoiceId $invoice): array;

    /**
     * The host's *Pay* link of an invoice that can still be paid (block D3), or null.
     *
     * @throws AccessDeniedException|NotAvailableException
     */
    public function payLink(InvoiceId $invoice): ?string;

    /**
     * Records a payment the host's gateway collected (block D3, its webhook): explicit tenant, the system actor, method
     * and origin `gateway`, dated `$paidOn` (the event's date in the tenant's zone; null: today), the reference
     * `<gateway>:<reference>`. The idempotency key (the gateway's event id) is in the gateway's own namespace (never a
     * manual key's) and makes a repeated webhook a no-op, also on another day (the date is not part of the request).
     * Refusals the webhook must handle (the money stays at the gateway, nothing is recorded): 422 `INV_017` (less or
     * nothing outstanding: a double payment, an old Pay link; refund it at the gateway), 409 `INV_002` (the invoice
     * takes no payment: voided, a pro-forma; refund it at the gateway), 422 `INPUT_001` `amount`
     * `error.payment_currency` (another currency; refund it), 404 (gate off, no such invoice in the tenant). The host's
     * pay page must re-check the outstanding amount before it charges.
     *
     * @throws NotAvailableException gate off, or no such invoice in the tenant
     * @throws ConflictException INV_002 no payment in this state
     * @throws InvalidInputException INPUT_001, INV_017, IDEMP_002
     */
    public function recordFromGateway(TenantRef $tenant, InvoiceId $invoice, Money $amount, string $gateway, string $reference, string $idempotencyKey, ?DateImmutable $paidOn = null): PaymentOutcome;

    /**
     * Records a refund the host's gateway made (block D3, its webhook) of `$amount` (> 0, the refunded amount; stored
     * negative) with the rules of {@see self::recordFromGateway()}: idempotent per gateway event, at most what was paid
     * (422 `INV_018`), also on a voided invoice.
     *
     * @throws NotAvailableException gate off, or no such invoice in the tenant
     * @throws ConflictException INV_002 no refund in this state
     * @throws InvalidInputException INPUT_001, INV_018, IDEMP_002
     */
    public function refundFromGateway(TenantRef $tenant, InvoiceId $invoice, Money $amount, string $gateway, string $reference, string $idempotencyKey, ?DateImmutable $refundedOn = null): PaymentOutcome;
}
