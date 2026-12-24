<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceLine;
use Nowo\InvoiceKitBundle\Domain\Model\InvoicePayment;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceTaxGroup;
use Nowo\InvoiceKitBundle\Domain\Model\StoredDocument;

use function array_diff;
use function array_keys;
use function in_array;
use function is_array;
use function is_string;

/**
 * The persistence guard of issued invoices (contract §11, defence in depth behind the domain): on every flush of the
 * kit's entity manager it refuses a change of any column of an invoice that was issued before the flush except the
 * delivery, document, payment, rectification total and note columns (and the lifecycle along the block B moves); any insert, update or delete of the lines or tax groups of such an
 * invoice (an issue flush, whose invoice was still a draft, inserts its groups); the deletion of an issued invoice; and
 * any update or deletion of a stored document (insert-only); any deletion of a payment, and any update of one but its
 * void (block D: `voidedAt` / `voidedBy` set once). The two exceptions: the customer redaction (the snapshot
 * columns, only with `redactedAt` in the same change set) and the document removal (a stored document deleted in the
 * flush that moves its invoice to `removed`). Only the kit's entities are inspected. Stateless.
 *
 * @internal
 */
final readonly class ImmutabilityGuard
{
    /** Customer snapshot columns the retention redaction may clear (with `redactedAt` in the same change set). */
    public const REDACTION = ['customerName', 'customerTaxId', 'customerTaxIdKey', 'customerTaxIdKind', 'customerAddressLine1', 'customerAddressLine2', 'customerPostalCode', 'customerCity', 'customerRegion', 'customerEmail', 'customerEmailKey'];

    /** Columns an issued invoice may still change (properties); `lifecycle` only along {@see self::TRANSITIONS}. */
    public const WRITABLE = ['deliveryStatus', 'lastSentAt', 'sendCount', 'internalNotes', 'pdfStatus', 'documentHash', 'paymentStatus', 'paidMinor', 'outstandingMinor', 'rectifiedTotalMinor', 'lastReminderStep', 'verifactuStatus', 'redactedAt', 'customerRefType', 'customerRefId', 'convertedInvoiceId', 'version', 'updatedAt'];

    /**
     * The lifecycle moves of an issued document by document type (block B): an invoice rectified (partially, then
     * voided), a pro-forma converted or withdrawn; a rectifying invoice has none. Any other change of `lifecycle` after
     * the issue is refused (the document type itself is not writable).
     */
    public const TRANSITIONS = [
        'invoice'  => ['issued>rectified_partially', 'issued>voided', 'rectified_partially>rectified_partially', 'rectified_partially>voided'],
        'proforma' => ['issued>converted', 'issued>withdrawn'],
    ];

    /**
     * Doctrine `onFlush` listener.
     *
     * @throws InvoiceLockedException
     */
    public function onFlush(OnFlushEventArgs $args): void
    {
        $manager = $args->getObjectManager();
        $uow     = $manager->getUnitOfWork();
        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Invoice && $this->wasIssued($manager, $entity->getId())) {
                $changes  = $uow->getEntityChangeSet($entity);
                $writable = isset($changes['redactedAt']) ? [...self::WRITABLE, ...self::REDACTION] : self::WRITABLE;
                $move     = $changes['lifecycle'] ?? null;
                $moved    = $move !== null && is_string($move[0]) && is_string($move[1]) && in_array($move[0] . '>' . $move[1], self::TRANSITIONS[$entity->getDocumentType()->value] ?? [], true);
                if (array_diff(array_keys($changes), $moved ? [...$writable, 'lifecycle'] : $writable) !== []) {
                    throw new InvoiceLockedException();
                }
            }
            if ($entity instanceof InvoicePayment) {
                $this->refusePaymentChange($uow->getEntityChangeSet($entity));
            }
            $this->refuseChild($manager, $entity);
        }
        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            $this->refuseChild($manager, $entity);
        }
        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if (($entity instanceof Invoice && $this->wasIssued($manager, $entity->getId())) || $entity instanceof InvoicePayment) {
                throw new InvoiceLockedException();
            }
            $this->refuseChild($manager, $entity);
        }
    }

    /**
     * A payment row changes only by its void (`voidedAt` and `voidedBy`, from nothing) or by the retention redaction of
     * its reference (to null, alone; block D).
     *
     * @param array<string, array{mixed, mixed}|mixed> $changes
     */
    private function refusePaymentChange(array $changes): void
    {
        $reference = $changes['reference'] ?? null;
        if (array_keys($changes) === ['reference'] && is_array($reference) && $reference[1] === null) {
            return;
        }
        $voided = $changes['voidedAt'] ?? null;
        if (array_diff(array_keys($changes), ['voidedAt', 'voidedBy']) !== [] || !is_array($voided) || $voided[0] !== null) {
            throw new InvoiceLockedException();
        }
    }

    /**
     * Refuses a change of a line or group of an issued invoice, and any change of a stored document but its insert.
     */
    private function refuseChild(EntityManagerInterface $manager, object $entity): void
    {
        $uow = $manager->getUnitOfWork();
        if ($entity instanceof StoredDocument && !$uow->isScheduledForInsert($entity) && (!$uow->isScheduledForDelete($entity) || !$this->removing($manager, $entity->getInvoiceId()))) {
            throw new InvoiceLockedException();
        }
        if (($entity instanceof InvoiceLine || $entity instanceof InvoiceTaxGroup) && $this->wasIssued($manager, $entity->getInvoiceId())) {
            throw new InvoiceLockedException();
        }
    }

    /**
     * Whether the managed invoice moves to `removed` in this flush (the only allowed deletion of a stored document).
     */
    private function removing(EntityManagerInterface $manager, string $invoiceId): bool
    {
        $invoice = $manager->getUnitOfWork()->tryGetById($invoiceId, Invoice::class);

        return $invoice instanceof Invoice && $invoice->getPdfStatus() === PdfStatus::Removed;
    }

    /**
     * Whether the invoice was issued before this flush: the original data of the managed invoice, else the stored row
     * (an unknown invoice counts as a draft: the insert of a new draft).
     */
    private function wasIssued(EntityManagerInterface $manager, string $invoiceId): bool
    {
        $uow     = $manager->getUnitOfWork();
        $managed = $uow->tryGetById($invoiceId, Invoice::class);
        if ($managed instanceof Invoice) {
            if ($uow->isScheduledForInsert($managed)) {
                return false;
            }
            // Doctrine moves the original data to the new values while it computes the change sets: the lifecycle
            // before this flush is the change set's old value, else the current one.
            $changes  = $uow->getEntityChangeSet($managed);
            $original = isset($changes['lifecycle']) ? $changes['lifecycle'][0] : $managed->getLifecycle()->value;

            return is_string($original) && $original !== Lifecycle::Draft->value;
        }
        $table     = $manager->getClassMetadata(Invoice::class)->getTableName();
        $lifecycle = $manager->getConnection()->fetchOne('SELECT lifecycle FROM ' . $table . ' WHERE id = ?', [$invoiceId]);

        return is_string($lifecycle) && $lifecycle !== Lifecycle::Draft->value;
    }
}
