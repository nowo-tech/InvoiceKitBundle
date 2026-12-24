<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceRateLimiterInterface;
use Nowo\InvoiceKitBundle\Application\Support\DocumentBuilder;
use Nowo\InvoiceKitBundle\Application\Support\Effects;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\Pricing;
use Nowo\InvoiceKitBundle\Application\Support\SeriesCatalogue;
use Nowo\InvoiceKitBundle\Application\Support\TaxOptions;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Numbering\NumberFormat;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSourceProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxRateCatalogueInterface;
use Nowo\InvoiceKitBundle\Domain\Read\CustomerInvoiceSummary;
use Nowo\InvoiceKitBundle\Domain\Read\DeliveryView;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDetail;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceFilter;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceLineView;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListResult;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceSeriesTotals;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceView;
use Nowo\InvoiceKitBundle\Domain\Read\RectificationView;
use Nowo\InvoiceKitBundle\Domain\Read\RectifyingInvoiceView;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesCurrencyTotals;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesOption;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesUsage;
use Nowo\InvoiceKitBundle\Domain\Read\SourceLedgerView;
use Nowo\InvoiceKitBundle\Domain\Read\StoredPdf;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxRuleResolver;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\DocumentHash;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function ksort;
use function preg_replace;

/**
 * Reads (contract §6): every call needs `view` and `amounts_view`. Lists are one count and one page query; the page
 * reads the invoice, its lines, its groups (frozen; computed for a draft) and its deliveries. The PDF is served only
 * after its hash re-check; a mismatch is audited, logged critically and never served. Also the totals by series
 * (D-20261129-24). Stateless.
 */
final readonly class InvoiceReader implements InvoiceReaderInterface, InvoiceTotalsBySeriesInterface
{
    private LoggerInterface $logger;

    /**
     * @param iterable<InvoiceSourceProviderInterface> $sources
     */
    public function __construct(
        private KitSupport $kit,
        private SeriesCatalogue $series,
        private InvoiceDocumentStoreInterface $documents,
        private InvoiceIssuerProviderInterface $issuers,
        private iterable $sources = [],
        ?LoggerInterface $logger = null,
        private ?InvoiceTaxRateCatalogueInterface $rates = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * A copy bound to another caller for one call.
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($this->kit->as($caller), $this->series, $this->documents, $this->issuers, $this->sources, $this->logger, $this->rates);
    }

    /**
     * {@inheritDoc}
     */
    public function list(InvoiceListQuery $query): InvoiceListResult
    {
        $context = $this->kit->access->context(InvoicePermission::View, InvoicePermission::AmountsView);
        $today   = $context->today();
        $found   = $this->kit->runner->read(fn (): array => $this->kit->store->search($context->tenant, $query, $today));
        $items   = [];
        foreach ($found['items'] as $invoice) {
            $items[] = self::view($invoice, $today);
        }

        return new InvoiceListResult($items, $found['total'], $query->page, $query->perPage);
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $invoiceId): InvoiceDetail
    {
        $context = $this->kit->access->context(InvoicePermission::View, InvoicePermission::AmountsView);

        return $this->kit->runner->read(function () use ($context, $invoiceId): InvoiceDetail { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $invoice = $this->kit->invoice($context, $invoiceId);
            $lines   = $this->kit->store->lines($context->tenant, $invoiceId);
            $draft   = $invoice->getLifecycle() === Lifecycle::Draft;
            $typed   = !$draft && $invoice->getDocumentType() === DocumentType::Proforma;
            $views   = [];
            foreach ($lines as $line) {
                // A draft's lines as typed (the edit form); an issued pro-forma's typed lines as its scenario applied
                // them; any other issued document's as the issue froze them.
                $tax     = $typed ? TaxRuleResolver::apply($invoice->getTaxScenario(), $line->toInput()) : $line->toInput();
                $views[] = new InvoiceLineView($line->getId(), $line->getPosition(), $line->getDescription(), $line->getQuantityE4(), $line->getUnitPriceMinor(), $line->getDiscountPercentE4(), $line->getDiscountMinor(), $line->getBaseMinor(), $tax->category, $tax->taxRateE4, $tax->exemptionCode, $line->getExemptionReason(), $line->getSupplyKind(), $line->getProductRef(), $line->getSku(), $line->getSourceLineRef(), $line->isSubjectToWithholding());
            }
            $profile = $this->issuers->issuerOf($context->tenant);
            if ($draft) {
                $inputs = [];
                foreach ($lines as $line) {
                    $inputs[] = $line->toInput();
                }
                $country   = $profile?->country();
                $catalogue = $country === null || !$this->rates instanceof InvoiceTaxRateCatalogueInterface ? [] : $this->rates->rates($country, TaxOptions::catalogueDate($invoice, $context->today()));
                $groups    = Pricing::price($country, $invoice->getCustomer()?->address, $inputs, $invoice->getCurrency(), $invoice->getCurrencyExponent(), $invoice->getRate(), TaxOptions::of($invoice, $profile, $catalogue))[2]->groups;
                $issuer    = null;
            } else {
                $groups = [];
                foreach ($this->kit->store->taxGroups($context->tenant, $invoiceId) as $group) {
                    $groups[] = $group->toTotal();
                }
                $issuer = $invoice->getIssuerSnapshot();
            }
            $deliveries = [];
            foreach ($this->kit->store->deliveries($context->tenant, $invoiceId) as $delivery) {
                $deliveries[] = new DeliveryView($delivery->getKind(), $delivery->getSentAt(), $delivery->getRecipients(), $delivery->getActorId());
            }

            return new InvoiceDetail(
                self::view($invoice, $context->today()),
                $views,
                $groups,
                $invoice->getCustomer(),
                $invoice->getCustomerRef(),
                $invoice->getSource(),
                $issuer,
                $invoice->getTaxScenario(),
                $invoice->getOperationDate(),
                $invoice->getRate(),
                $invoice->getSurchargeMinor(),
                $invoice->getWithholdingRateE4(),
                $invoice->getWithholdingMinor(),
                $invoice->getTaxEurMinor(),
                $invoice->getTotalEurMinor(),
                $invoice->getPaymentTerms(),
                $invoice->getCustomerNotes(),
                $invoice->getInternalNotes(),
                DocumentBuilder::mentionsOf($invoice->getLegalMentions()),
                $deliveries,
                $invoice->getDocumentHash(),
                $invoice->getVerifactuStatus(),
                $invoice->getLocale(),
                $invoice->getCreatedBy(),
                $invoice->getIssuedBy(),
                $this->rectifies($invoice),
                $this->rectifiedBy($context, $invoice),
                $invoice->getProformaId(),
                $invoice->getConvertedInvoiceId(),
                $invoice->getVies(),
                $invoice->isViesOverridden(),
                $invoice->appliesRecargo(),
                TaxRuleResolver::offersWithholding($draft ? $profile?->country() : ($issuer['country'] ?? null), $invoice->getCustomer()?->address, ($invoice->getCustomer()->kind ?? CustomerKind::Business) === CustomerKind::Business),
                $invoice->getRecargoOverride(),
                $invoice->getWithholdingChoiceE4(),
            );
        });
    }

    /**
     * What a rectifying invoice rectifies (null for any other type).
     */
    private function rectifies(Invoice $invoice): ?RectificationView
    {
        $id     = $invoice->getRectifiesInvoiceId();
        $number = $invoice->getRectifiedNumber();
        $date   = $invoice->getRectifiedIssueDate();
        $kind   = $invoice->getRectificationKind();
        $cause  = $invoice->getRectificationCause();

        return $id === null || $number === null || !$date instanceof DateImmutable || !$kind instanceof RectificationKind || !$cause instanceof RectificationCause ? null : new RectificationView($id, $number, $date, $kind, $cause);
    }

    /**
     * The rectifying invoices of an invoice (one query; none for another type).
     *
     * @return list<RectifyingInvoiceView>
     */
    private function rectifiedBy(InvoiceContext $context, Invoice $invoice): array
    {
        if ($invoice->getDocumentType() !== DocumentType::Invoice || $invoice->getLifecycle() === Lifecycle::Draft) {
            return [];
        }
        $out = [];
        foreach ($this->kit->store->rectifyingOf($context->tenant, $invoice->getId()) as $rectifying) {
            $out[] = new RectifyingInvoiceView($rectifying->getId(), $rectifying->getNumber(), $rectifying->getIssueDate(), $rectifying->getLifecycle(), $rectifying->getRectificationKind() ?? RectificationKind::Differences, new Money($rectifying->getTotalMinor(), Currency::of($rectifying->getCurrency())));
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function pdf(string $invoiceId): StoredPdf
    {
        $context = $this->kit->access->context(InvoicePermission::View, InvoicePermission::AmountsView);
        $this->kit->limit($context, InvoiceRateLimiterInterface::PDF);
        /** @var array{0: Invoice, 1: ?string} $read */
        $read = $this->kit->runner->read(function () use ($context, $invoiceId): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $invoice = $this->kit->invoice($context, $invoiceId);
            if ($invoice->getLifecycle() === Lifecycle::Draft) {
                throw new ConflictException(ConflictException::STATE);
            }
            if ($invoice->getPdfStatus() !== PdfStatus::Stored) {
                throw new ConflictException(ConflictException::PDF_NOT_READY, 2);
            }

            return [$invoice, $this->documents->get($context->tenant, $invoiceId)];
        });
        [$invoice, $bytes] = $read;
        $hash              = (string) $invoice->getDocumentHash();
        if ($bytes === null || $hash === '' || !(new DocumentHash($hash))->matches($bytes)) {
            $this->logger->critical('nowo_invoice_kit: a stored invoice document does not match its hash.', ['invoice' => $invoiceId]);
            $effects = new Effects();
            $this->kit->audit($effects, $context, 'invoice.document_tampered', $invoiceId, $invoice->getNumber());
            $effects->release(null, $this->kit->sink);

            throw new DocumentTamperedException();
        }
        $number = (string) $invoice->getNumber();

        return new StoredPdf($invoiceId, $number, $bytes, $hash, preg_replace('/[^A-Za-z0-9._-]/', '_', $number) . '.pdf');
    }

    /**
     * {@inheritDoc}
     */
    public function sourceLedger(SourceRef $source): SourceLedgerView
    {
        $context  = $this->kit->access->context(InvoicePermission::View, InvoicePermission::AmountsView);
        $document = null;
        foreach ($this->sources as $provider) {
            if ($provider->type() === $source->type) {
                $document = $provider->document($context->tenant, $source);
                break;
            }
        }
        if (!$document instanceof SourceDocument) {
            throw new NotAvailableException();
        }
        $today    = $context->today();
        $invoices = $this->kit->runner->read(fn (): array => $this->kit->store->bySource($context->tenant, $source));
        $issued   = 0;
        $drafts   = 0;
        $views    = [];
        foreach ($invoices as $invoice) {
            $views[] = self::view($invoice, $today);
            // Only invoices count against a source (a pro-forma has no fiscal value), each with its total less its
            // rectifications (a voided one 0).
            if ($invoice->getDocumentType() !== DocumentType::Invoice || $invoice->getCurrency() !== $document->currency->code) {
                continue;
            }
            if ($invoice->getLifecycle()->isIssued()) {
                $issued += $invoice->invoicedMinor();
            } else {
                $drafts += $invoice->getTotalMinor();
            }
        }

        return new SourceLedgerView($source, $document->currency->code, $document->totalMinor, $issued, $drafts, $views);
    }

    /**
     * {@inheritDoc}
     */
    public function series(DocumentType $type = DocumentType::Invoice): array
    {
        $context = $this->kit->access->context(InvoicePermission::View, InvoicePermission::AmountsView);
        $today   = $context->today();
        $options = [];
        foreach ($this->series->all($context->tenant, $type) as $i => $series) {
            $next      = $this->kit->runner->read(fn (): int => $this->kit->store->peekValue($context->tenant, $type, $series->key, NumberFormat::scope($series->format, $today, $series->key)));
            $options[] = new SeriesOption($series, $i === 0, NumberFormat::render($series->format, $today, $next, $series->key));
        }

        return $options;
    }

    /**
     * {@inheritDoc}
     */
    public function seriesInUse(DocumentType $type = DocumentType::Invoice): array
    {
        $context = $this->kit->access->context(InvoicePermission::View, InvoicePermission::AmountsView);
        $labels  = $this->labels($context->tenant, [$type]);
        $out     = [];
        foreach ($this->kit->runner->read(fn (): array => $this->kit->store->seriesInUse($context->tenant, $type)) as $row) {
            $out[] = new SeriesUsage($row['series'], $labels[$row['series']] ?? $row['label'], $row['count'], isset($labels[$row['series']]));
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function totals(InvoiceFilter $filter = new InvoiceFilter()): array
    {
        $context = $this->kit->access->context(InvoicePermission::View, InvoicePermission::AmountsView);
        $types   = $filter->types === [] ? DocumentType::cases() : $filter->types;
        $labels  = $this->labels($context->tenant, $types);
        $today   = $context->today();
        /** @var array{0: list<array{series: string, currency: string, count: int, net: int, tax: int, surcharge: int, withholding: int, total: int}>, 1: array<string, string>} $read */
        $read = $this->kit->runner->read(function () use ($context, $filter, $today, $types): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $snapshots = [];
            foreach ($types as $type) {
                foreach ($this->kit->store->seriesInUse($context->tenant, $type) as $row) {
                    $snapshots[$row['series']] ??= $row['label'];
                }
            }

            return [$this->kit->store->totalsBySeries($context->tenant, $filter, $today), $snapshots];
        });
        [$rows, $snapshots] = $read;
        $by                 = [];
        foreach ($rows as $row) {
            $key = $row['series'];
            $by[$key] ??= ['count' => 0, 'currencies' => []];
            $by[$key]['count'] += $row['count'];
            $by[$key]['currencies'][] = new SeriesCurrencyTotals($row['currency'], $row['count'], $row['net'], $row['tax'], $row['surcharge'], $row['withholding'], $row['total']);
        }
        $out = [];
        foreach ($by as $key => $group) {
            $out[] = new InvoiceSeriesTotals((string) $key, $labels[$key] ?? $snapshots[$key] ?? (string) $key, $group['count'], $group['currencies']);
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function counts(CustomerRef $customer): CustomerInvoiceSummary
    {
        $context = $this->kit->access->context(InvoicePermission::View);
        $amounts = $context->caller->isGranted(InvoicePermission::AmountsView, $context->tenant, $context->actor);
        $today   = $context->today();
        $byLife  = [];
        $byPay   = [];
        $unsent  = 0;
        $overdue = 0;
        $sums    = [];
        $count   = 0;
        foreach ($this->kit->runner->read(fn (): array => $this->kit->store->byCustomer($context->tenant, $customer)) as $invoice) {
            ++$count;
            $view                            = self::view($invoice, $today);
            $byLife[$view->lifecycle->value] = ($byLife[$view->lifecycle->value] ?? 0) + 1;
            if (!$view->lifecycle->isIssued()) {
                continue;
            }
            if ($view->type === DocumentType::Proforma) {
                // A pro-forma has no fiscal value: counted by lifecycle only, never in the payments or the amounts.
                continue;
            }
            // Payment buckets hold invoices to collect: never a rectifying invoice (settled through its original) nor a
            // voided invoice (annulled, not paid).
            if ($invoice->isPayable()) {
                $byPay[$view->payment->value] = ($byPay[$view->payment->value] ?? 0) + 1;
            }
            $unsent += $view->delivery === DeliveryStatus::NotSent ? 1 : 0;
            $overdue += $view->overdue ? 1 : 0;
            $sums[$view->currency] ??= ['total' => 0, 'outstanding' => 0];
            $sums[$view->currency]['total'] += $view->totalMinor;
            $sums[$view->currency]['outstanding'] += $view->outstandingMinor;
        }
        ksort($sums);

        return new CustomerInvoiceSummary($customer, $count, $byLife, $byPay, $unsent, $overdue, $amounts ? $sums : null);
    }

    /**
     * The current catalogue labels of the types' series, by key (the first type's label wins).
     *
     * @param list<DocumentType> $types
     *
     * @return array<string, string>
     */
    private function labels(TenantRef $tenant, array $types): array
    {
        $labels = [];
        foreach ($types as $type) {
            foreach ($this->series->catalogue($tenant, $type) as $series) {
                $labels[$series->key] ??= $series->label;
            }
        }

        return $labels;
    }

    /**
     * The list row of an invoice; overdue derived against today in the tenant's zone.
     */
    public static function view(Invoice $invoice, DateImmutable $today): InvoiceView
    {
        $lifecycle = $invoice->getLifecycle();
        $due       = $invoice->getDueDate();
        $overdue   = ($lifecycle === Lifecycle::Issued || $lifecycle === Lifecycle::RectifiedPartially) && $invoice->getOutstandingMinor() > 0 && $due instanceof DateImmutable && $due->compare($today) < 0;

        return new InvoiceView($invoice->getId(), $invoice->getDocumentType(), $lifecycle, $invoice->getSeriesKey(), $invoice->getSeriesLabel(), $invoice->getNumber(), $invoice->getIssueDate(), $due, $invoice->getCustomerName(), $invoice->getCurrency(), $invoice->getCurrencyExponent(), $invoice->getNetMinor(), $invoice->getTaxMinor(), $invoice->getTotalMinor(), $invoice->getDeliveryStatus(), $invoice->getPaymentStatus(), $invoice->getPdfStatus(), $invoice->getOutstandingMinor(), $overdue, $invoice->getVersion(), $invoice->getCreatedAt());
    }
}
