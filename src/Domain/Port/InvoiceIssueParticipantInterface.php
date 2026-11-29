<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;
use Nowo\InvoiceKitBundle\Domain\Read\IssuedInvoiceRecord;

/**
 * A participant of the issue unit (contract §9 step 7): called inside unit 1, after the number is drawn and the invoice
 * frozen, **on the same connection and inside the same transaction** (it must not open, commit or roll back one of its
 * own; a nested savepoint is fine). Any exception rolls unit 1 back (the number is returned); a retryable storage error
 * (deadlock, lock wait, or an exception the transaction contract marks retryable) replays the whole unit, so the
 * participant must be idempotent per attempt, keep nothing between calls and do no external I/O (an HTTP call or a
 * message would be repeated on every replay). Its answer becomes the invoice's
 * `verifactu_status`. Default: none ({@see VerifactuStatus::Off}). Block C's VeriFactu bridge chains the record here.
 */
interface InvoiceIssueParticipantInterface
{
    /**
     * Takes part in the issue of one invoice; the VeriFactu status to record.
     */
    public function participate(IssuedInvoiceRecord $record): VerifactuStatus;
}
