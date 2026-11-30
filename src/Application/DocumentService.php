<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Nowo\InvoiceKitBundle\Application\Support\DocumentBuilder;
use Nowo\InvoiceKitBundle\Application\Support\Effects;
use Nowo\InvoiceKitBundle\Application\Support\IssuerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\RenderMode;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceDocumentStored;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceLine;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceTaxGroup;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAuditSinkInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceBrandProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentRendererInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSecretBoxInterface;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\DocumentHash;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceBrand;
use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function strlen;

/**
 * The stored PDF of an issued invoice (contract §9 "render" and unit 2, §13): renders the frozen invoice outside every
 * transaction, then stores it in its own unit under the invoice's lock (pending or failed → stored; already stored ⇒
 * nothing). A render failure marks the document failed (logged without data); `nowo:invoice-kit:documents:render`
 * retries. No permission check: it runs right after an issue that was checked, or from the console. Stateless.
 */
final readonly class DocumentService
{
    /** Purpose of the sealed IBAN of an issuer snapshot. */
    public const SNAPSHOT_IBAN_PURPOSE = 'invoice.issuer_iban';

    private LoggerInterface $logger;

    /**
     * Wires the collaborators (`$renderer` null: documents stay failed until a renderer exists).
     */
    public function __construct(
        private InvoiceStoreInterface $store,
        private TransactionRunnerInterface $runner,
        private InvoiceDocumentStoreInterface $documents,
        private InvoiceBrandProviderInterface $brands,
        private InvoiceSecretBoxInterface $box,
        private InvoiceAuditSinkInterface $sink,
        private ClockInterface $clock,
        private ?InvoiceDocumentRendererInterface $renderer = null,
        private ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Renders and stores the document of an issued invoice; its status afterwards (`stored`, `failed`, or the current
     * one when there was nothing to do).
     */
    public function store(TenantRef $tenant, string $invoiceId): PdfStatus
    {
        /** @var array{0: Invoice, 1: list<InvoiceLine>, 2: list<InvoiceTaxGroup>}|null $read */
        $read = $this->runner->read(function () use ($tenant, $invoiceId): ?array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $invoice = $this->store->invoice($tenant, $invoiceId);
            if (!$invoice instanceof Invoice || ($invoice->getPdfStatus() !== PdfStatus::Pending && $invoice->getPdfStatus() !== PdfStatus::Failed)) {
                return null;
            }

            return [$invoice, $this->store->lines($tenant, $invoiceId), $this->store->taxGroups($tenant, $invoiceId)];
        });
        if ($read === null) {
            return $this->status($tenant, $invoiceId);
        }
        [$invoice, $lines, $groups] = $read;
        $pdf                        = $this->render($tenant, $invoice, $lines, $groups);
        $effects                    = new Effects();
        $status                     = $this->runner->write(function () use ($tenant, $invoiceId, $pdf, $effects): PdfStatus { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $effects->clear();
            $invoice = $this->store->invoice($tenant, $invoiceId, true);
            if (!$invoice instanceof Invoice || ($invoice->getPdfStatus() !== PdfStatus::Pending && $invoice->getPdfStatus() !== PdfStatus::Failed)) {
                return $invoice?->getPdfStatus() ?? PdfStatus::None;
            }
            $now = $this->now();
            if (!$pdf instanceof RenderedPdf) {
                if ($invoice->getPdfStatus() === PdfStatus::Pending) {
                    $invoice->markDocumentFailed($now);
                    $effects->audit(new AuditEntry($tenant, null, 'invoice.document.failed', $now, $invoiceId, $invoice->getNumber(), [], 'system'));
                }

                return PdfStatus::Failed;
            }
            $this->documents->put($tenant, $invoiceId, $pdf, $invoice->getCustomer()->locale ?? $invoice->getLocale());
            // The hash of the bytes the store keeps: a store that already held an earlier render of this invoice (a
            // put that outlived its rolled-back unit) keeps those bytes, and downloads are checked against them. A
            // store joining the unit (the database store) answers null until the commit: the new render is kept.
            $kept = $this->documents->get($tenant, $invoiceId) ?? $pdf->bytes;
            $hash = DocumentHash::of($kept);
            $invoice->markDocumentStored($hash->value, $now);
            $effects->audit(new AuditEntry($tenant, null, 'invoice.document.stored', $now, $invoiceId, $invoice->getNumber(), ['bytes' => strlen($kept)], 'system'));
            $effects->event(new InvoiceDocumentStored($tenant, null, $now, $invoiceId, $hash->value));

            return PdfStatus::Stored;
        });
        $effects->release($this->dispatcher, $this->sink);

        return $status;
    }

    /**
     * Retries the failed documents and the pending ones older than `$staleSeconds` (an in-flight render is left alone;
     * oldest first, at most `$limit`); how many were stored.
     */
    public function retry(?TenantRef $tenant, int $limit, int $staleSeconds = 300): int
    {
        $stored = 0;
        $before = $this->now()->modify('-' . $staleSeconds . ' seconds');
        foreach ($this->runner->read(fn (): array => $this->store->pendingDocuments($tenant, $before, $limit)) as $row) {
            if ($this->store(new TenantRef($row['tenant']), $row['id']) === PdfStatus::Stored) {
                ++$stored;
            }
        }

        return $stored;
    }

    /**
     * The frozen document of an issued invoice rendered in final mode, or null when there is no renderer or it failed.
     *
     * @param list<InvoiceLine> $lines
     * @param list<InvoiceTaxGroup> $groups
     */
    private function render(TenantRef $tenant, Invoice $invoice, array $lines, array $groups): ?RenderedPdf
    {
        if (!$this->renderer instanceof InvoiceDocumentRendererInterface) {
            return null;
        }
        try {
            $customer = $invoice->getCustomer();
            $totals   = [];
            foreach ($groups as $group) {
                $totals[] = $group->toTotal();
            }
            $issuer   = IssuerSnapshot::profile($invoice->getIssuerSnapshot() ?? [], $this->iban($tenant, $invoice->getIssuerIbanSealed()));
            $document = DocumentBuilder::build($invoice, $lines, $totals, $issuer, $customer, $customer->locale ?? $invoice->getLocale(), DocumentBuilder::mentionsOf($invoice->getLegalMentions()));
            $brand    = $this->brands->brandOf($tenant);
            if ($issuer->logoDataUri !== null) {
                $brand = new InvoiceBrand($brand->name, $issuer->logoDataUri, $brand->primaryColor, $brand->textColor);
            }

            return $this->renderer->render($document, $brand, RenderMode::Final);
        } catch (Throwable $e) {
            $this->logger->error('nowo_invoice_kit: the invoice document could not be rendered ({class}).', ['class' => $e::class, 'invoice' => $invoice->getId()]);

            return null;
        }
    }

    /**
     * The IBAN of an issuer snapshot (opened only for the render).
     */
    public function iban(TenantRef $tenant, ?string $sealed): ?Iban
    {
        if ($sealed === null) {
            return null;
        }
        try {
            return new Iban($this->box->unseal($sealed, new SecretContext($tenant, self::SNAPSHOT_IBAN_PURPOSE)));
        } catch (Throwable) {
            return null;
        }
    }

    private function status(TenantRef $tenant, string $invoiceId): PdfStatus
    {
        return $this->runner->read(fn (): PdfStatus => $this->store->invoice($tenant, $invoiceId)?->getPdfStatus() ?? PdfStatus::None);
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }
}
