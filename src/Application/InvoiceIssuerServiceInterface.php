<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Read\IssueOutcome;
use Nowo\TransactionContract\ConcurrencyConflict;

/**
 * Issues a draft (contract §9, Q-IK-3). Before unit 1 (no lock): the issuer (missing fields ⇒ INV_003), the customer
 * snapshot re-read through the customer port when the draft has a customer reference (missing or hidden ⇒ 422), the
 * exchange rate of a non-euro invoice of a Spanish issuer (none ⇒ INV_003 `missing: [rate]`; an `ecb` rate of another
 * date re-fetched for the issue date). Unit 1 draws the number under the sequence row lock, snapshots issuer and
 * customer, freezes lines, groups, totals and mentions; the PDF is rendered after the commit and stored in unit 2
 * (pending → stored; a failure leaves it failed, retried by `nowo:invoice-kit:documents:render`). The issue participant
 * (`InvoiceIssueParticipantInterface`, block C) runs inside unit 1.
 */
interface InvoiceIssuerServiceInterface
{
    /**
     * Issues the draft at `$expectedVersion`.
     *
     * @throws AccessDeniedException|NotAvailableException
     * @throws IssuerIncompleteException INV_003 (issuer fields, or `rate`)
     * @throws InvalidInputException INV_004 series unavailable, INPUT_001 customer / lines incomplete
     * @throws ConflictException INV_001 stale, INV_002 not a draft, INV_005 number taken (overlapping series formats),
     *                           INV_013 chronology (an earlier issue date than the series' latest)
     * @throws RateLimitedException `rate_limits.issue`
     * @throws ConcurrencyConflict CONFLICT_001 (unit 1), CONFLICT_002 (`committed`: the store unit after the issue)
     */
    public function issue(string $invoiceId, int $expectedVersion, IssueOptions $options = new IssueOptions()): IssueOutcome;
}
