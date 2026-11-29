<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Read\DeliveryOutcome;
use Nowo\TransactionContract\ConcurrencyConflict;

/**
 * Sends an issued invoice (FR-012): needs the stored PDF; the e-mail goes out after a claim unit, the delivery is
 * recorded in a second unit only when the mail sender accepted it (a failure records nothing; sending again is safe).
 */
interface DeliveryServiceInterface
{
    /**
     * Sends the invoice.
     *
     * @throws AccessDeniedException|InvalidInputException|NotAvailableException
     * @throws ConflictException INV_002 not allowed, INV_011 PDF not ready (Retry-After)
     * @throws UnavailableException INV_009 no mail sender, or the hand-over failed
     * @throws RateLimitedException `rate_limits.send`
     * @throws ConcurrencyConflict CONFLICT_001 before the mail left; CONFLICT_002 (`committed`) when recording the send
     *                             hit a final lock conflict after the mail left (do not retry: delivery is at least once)
     */
    public function send(string $invoiceId, SendInput $input): DeliveryOutcome;

    /**
     * Whether a mail sender is installed.
     */
    public function canSend(): bool;
}
