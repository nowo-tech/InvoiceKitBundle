<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use DateTimeInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAuditSinkInterface;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The default audit sink: one PSR log line per entry (info level, channel of the host's logger) with ids, codes and
 * counts only. Stateless.
 */
final readonly class LoggerAuditSink implements InvoiceAuditSinkInterface
{
    private LoggerInterface $logger;

    /**
     * Wires the logger (null, as a missing `logger` service passes, discards the entries).
     */
    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * {@inheritDoc}
     */
    public function record(AuditEntry $entry): void
    {
        $this->logger->info('nowo_invoice_kit audit {action}', [
            'action'  => $entry->action,
            'tenant'  => $entry->tenant->value,
            'actor'   => $entry->actor?->value,
            'invoice' => $entry->invoiceId,
            'number'  => $entry->number,
            'channel' => $entry->channel,
            'at'      => $entry->at->format(DateTimeInterface::ATOM),
            'data'    => $entry->data,
        ]);
    }
}
