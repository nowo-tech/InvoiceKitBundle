<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Read\IssueOutcome;

/**
 * Issues a draft (contract §9, Q-IK-3): unit 1 draws the number under the sequence row lock, snapshots issuer and
 * customer, freezes lines, groups, totals and mentions; the PDF is rendered after the commit and stored in unit 2
 * (pending → stored; a failure leaves it failed, retried by `nowo:invoice-kit:documents:render`).
 */
interface InvoiceIssuerServiceInterface
{
    /**
     * Issues the draft at `$expectedVersion`.
     *
     * @throws NotAvailableException|AccessDeniedException
     * @throws IssuerIncompleteException INV_003
     * @throws InvalidInputException INV_004 series unavailable, INPUT_001 customer / lines incomplete
     * @throws ConflictException INV_001 stale, INV_002 not a draft, INV_005 number taken
     */
    public function issue(string $invoiceId, int $expectedVersion, IssueOptions $options = new IssueOptions()): IssueOutcome;
}
