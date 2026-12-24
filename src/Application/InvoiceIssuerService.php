<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceRateLimiterInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceTextsInterface;
use Nowo\InvoiceKitBundle\Application\Support\Effects;
use Nowo\InvoiceKitBundle\Application\Support\IssuerSnapshot;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\Pricing;
use Nowo\InvoiceKitBundle\Application\Support\SeriesCatalogue;
use Nowo\InvoiceKitBundle\Application\Support\TaxOptions;
use Nowo\InvoiceKitBundle\Application\Support\ViesCheck;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceIssued;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceRectified;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceTaxGroup;
use Nowo\InvoiceKitBundle\Domain\Numbering\NumberFormat;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceCustomerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceExchangeRateProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssueParticipantInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSecretBoxInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSourceProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxRateCatalogueInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceViesCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Read\IssuedInvoiceRecord;
use Nowo\InvoiceKitBundle\Domain\Read\IssueOutcome;
use Nowo\InvoiceKitBundle\Domain\Read\RectifiedInvoiceRef;
use Nowo\InvoiceKitBundle\Domain\Tax\Rounding;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxRuleResolver;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TaxRateOption;
use Nowo\InvoiceKitBundle\Domain\Value\ViesResult;
use Nowo\TransactionContract\ConcurrencyConflict;
use Throwable;

use function count;
use function implode;

/**
 * Issues a draft (contract §9, Q-IK-3). Before unit 1 (no lock): rate limit, issuer completeness, the customer snapshot
 * re-read through the customer port, the exchange rate of a non-euro invoice of a Spanish issuer (required; an `ecb`
 * rate of another day re-fetched for the issue date). Unit 1 locks the draft, recomputes its totals under the issuer's
 * scenario, draws the number under the sequence row lock (chronology guard), re-checks the number is free, freezes
 * issuer and customer snapshots, groups, mentions and the series label, runs the issue participant, and commits: a
 * rollback returns the number (gapless). The PDF is rendered after the commit and stored in unit 2
 * ({@see DocumentService}); a lock conflict there answers `CONFLICT_002`. Stateless.
 *
 * Block B: the VIES answer is checked again before unit 1 and decides the reverse charge under the draft's lock (never
 * a silent change of the draft's scenario); a rectifying invoice locks its original after itself, re-reads it and
 * records itself there (the cumulative limit per currency, `INV_014`; the original becomes `rectified_partially` or
 * `voided`) before the number is drawn, audited `invoice.rectified` (ids, numbers, kind, cause; no amount) with the
 * event {@see InvoiceRectified}; the issue participant receives the rectified invoice; a pro-forma never reaches the
 * participant and is never checked against its source.
 */
final readonly class InvoiceIssuerService implements InvoiceIssuerServiceInterface
{
    /**
     * @param iterable<InvoiceSourceProviderInterface> $sources
     */
    public function __construct(
        private KitSupport $kit,
        private SeriesCatalogue $series,
        private InvoiceIssuerProviderInterface $issuers,
        private InvoiceTaxRateCatalogueInterface $rates,
        private InvoiceSecretBoxInterface $box,
        private InvoiceTextsInterface $texts,
        private DocumentService $documents,
        private iterable $sources = [],
        private ?InvoiceCustomerProviderInterface $customers = null,
        private ?InvoiceExchangeRateProviderInterface $exchangeRates = null,
        private ?InvoiceIssueParticipantInterface $participant = null,
        private ?InvoiceViesCheckerInterface $vies = null,
    ) {
    }

    /**
     * A copy bound to another caller for one call.
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($this->kit->as($caller), $this->series, $this->issuers, $this->rates, $this->box, $this->texts, $this->documents, $this->sources, $this->customers, $this->exchangeRates, $this->participant, $this->vies);
    }

    /**
     * {@inheritDoc}
     *
     * @throws AccessDeniedException|ConflictException|InvalidInputException|IssuerIncompleteException|NotAvailableException|RateLimitedException
     * @throws ConcurrencyConflict a final lock conflict (`committed` when it happened in the store unit, after the issue)
     */
    public function issue(string $invoiceId, int $expectedVersion, IssueOptions $options = new IssueOptions()): IssueOutcome
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $this->kit->limit($context, InvoiceRateLimiterInterface::ISSUE);
        $issuer  = $this->issuers->issuerOf($context->tenant);
        $missing = $issuer instanceof IssuerProfile ? $issuer->missingFields() : IssuerProfile::REQUIRED;
        if ($missing !== [] || !$issuer instanceof IssuerProfile) {
            throw new IssuerIncompleteException($missing);
        }
        $today = $context->today();
        /** @var Invoice $draft */
        $draft      = $this->kit->runner->read(fn (): Invoice => $this->kit->invoice($context, $invoiceId));
        $rectifying = $draft->getDocumentType() === DocumentType::Rectifying;
        // A rectifying invoice keeps its original's customer, rate and tax treatment: nothing is re-read for it.
        $customer = $rectifying ? null : $this->customer($context, $draft);
        $rate     = $rectifying ? null : $this->rate($issuer, $draft, $today);
        $country  = (string) $issuer->country();
        // A rectifying invoice is checked and priced under its original's catalogue (the rates it was issued with).
        $catalogue = $this->rates->rates($country, TaxOptions::catalogueDate($draft, $today));
        $full      = $draft->getRectificationKind() === RectificationKind::Full;
        $sealed    = $issuer->iban instanceof Iban ? $this->box->seal($issuer->iban->value, new SecretContext($context->tenant, DocumentService::SNAPSHOT_IBAN_PURPOSE)) : null;
        // The VIES answer again (block B), before unit 1: external I/O never runs under a lock.
        $vies = $rectifying ? false : ViesCheck::run($this->vies, $country, $customer ?? $draft->getCustomer(), $context->now);
        try {
            /** @var array{0: string, 1: int, 2: list<string>} $issued */
            $issued = $this->kit->write($context, function (Effects $effects) use ($context, $invoiceId, $expectedVersion, $issuer, $catalogue, $full, $sealed, $options, $customer, $rate, $today, $vies): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $warnings = [];
                $invoice  = $this->kit->draft($context, $invoiceId, $expectedVersion);
                $type     = $invoice->getDocumentType();
                // Lock order: the draft, then the original of a rectifying invoice (re-read under its lock), then the
                // sequence row.
                $original = $type === DocumentType::Rectifying ? $this->kit->invoice($context, (string) $invoice->getRectifiesInvoiceId(), true) : null;
                if ($customer instanceof CustomerSnapshot) {
                    $invoice->changeCustomer($invoice->getCustomerRef(), $customer, $context->now);
                }
                if ($rate instanceof ExchangeRate) {
                    $invoice->changeRate($rate, $context->now);
                    $this->kit->audit($effects, $context, 'invoice.rate.set', $invoice->getId(), null, ['source' => $rate->source, 'currency' => $rate->currency->code]);
                }
                $reverse  = $vies === false ? null : $this->reverseCharge($effects, $context, $invoice, $vies, $options, $warnings);
                $snapshot = $invoice->getCustomer();
                $lines    = $this->kit->store->lines($context->tenant, $invoice->getId());
                $errors   = [];
                if (!$snapshot instanceof CustomerSnapshot) {
                    $errors['customer'] = 'error.customer_required';
                } elseif ($snapshot->kind === CustomerKind::Business && !$snapshot->taxId instanceof TaxId) {
                    $errors['customer.tax_id'] = 'error.customer_tax_id_required';
                }
                if ($lines === []) {
                    $errors['lines'] = 'error.lines_required';
                }
                $inputs = [];
                foreach ($lines as $n => $line) {
                    $input    = $line->toInput();
                    $inputs[] = $input;
                    // A full rectifying invoice's lines are its original's, negated: never re-checked against a catalogue.
                    if (!$full && $catalogue !== [] && $input->category === TaxCategory::Standard && !$this->inCatalogue($input->taxRateE4, $catalogue)) {
                        $errors['lines.' . $n . '.tax_rate'] = 'error.tax_rate_unknown';
                    }
                }
                if ($errors !== [] || !$snapshot instanceof CustomerSnapshot) {
                    throw new InvalidInputException($errors);
                }
                $series                        = $this->series->resolve($context->tenant, $type, $invoice->getSeriesKey());
                [$scenario, $applied, $totals] = Pricing::price($issuer->country(), $snapshot->address, $inputs, $invoice->getCurrency(), $invoice->getCurrencyExponent(), $invoice->getRate(), TaxOptions::of($invoice, $issuer, $catalogue, null, $reverse));
                if ($totals->totalMinor < 0 && $type !== DocumentType::Rectifying) {
                    throw InvalidInputException::field('lines', 'error.negative_total');
                }
                $source = $invoice->getSource();
                if ($type === DocumentType::Invoice && $source instanceof SourceRef && $this->overInvoiced($context, $source, $invoice->getCurrency(), $totals->totalMinor, $invoice->getId())) {
                    if (!$options->confirmOverInvoicing) {
                        throw InvalidInputException::field('confirm_over_invoicing', 'error.over_invoicing');
                    }
                    $warnings[] = 'over_invoicing';
                    $this->kit->audit($effects, $context, 'invoice.over_invoicing_confirmed', $invoice->getId());
                }
                // The cumulative limit of the original, checked under its row lock before a number is drawn.
                $state = $original instanceof Invoice ? $this->rectify($original, $invoice, $totals->totalMinor, $context) : null;
                $value = $this->kit->store->nextValue($context->tenant, $type, $series->key, NumberFormat::scope($series->format, $today, $series->key), $today);
                if ($value === null) {
                    throw new ConflictException(ConflictException::CHRONOLOGY, null, null, ['series' => $series->key]);
                }
                $number = NumberFormat::number($series->format, $today, $value, $series->key);
                if ($this->kit->store->numberTaken($context->tenant, $number->value)) {
                    throw new ConflictException(ConflictException::NUMBER_TAKEN, null, null, ['reason' => 'series_overlap', 'series' => $series->key]);
                }
                $locale   = $snapshot->locale ?? $invoice->getLocale();
                $mentions = [];
                foreach (TaxRuleResolver::mentions($scenario, $applied, $issuer->country()) as $key) {
                    $mentions[] = $this->texts->translate($key, [], $locale);
                }
                $fields = IssuerSnapshot::fields($issuer);
                // The applied tax is frozen onto the lines (still draft rows in this unit): an issued invoice reads as issued.
                // A pro-forma (no fiscal value) keeps its typed lines: its conversion re-applies the invoice's scenario.
                if ($type !== DocumentType::Proforma) {
                    foreach ($lines as $n => $line) {
                        $line->freezeTax($applied[$n]);
                    }
                }
                $invoice->issue($number, $series, $today, $context->actor->value, $fields, $sealed, $mentions === [] ? null : implode("\n", $mentions), $scenario, $totals, $context->now);
                foreach ($totals->groups as $group) {
                    $this->kit->store->add(new InvoiceTaxGroup($invoice->getId(), $context->tenant->value, $group->key, $group)); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
                }
                // A pro-forma has no fiscal value: never a VeriFactu record.
                if ($type !== DocumentType::Proforma && $this->participant instanceof InvoiceIssueParticipantInterface) {
                    $kind   = $invoice->getRectificationKind();
                    $status = $this->participant->participate(new IssuedInvoiceRecord(
                        $context->tenant,
                        $invoice->getId(),
                        $type,
                        $number->value,
                        $series->key,
                        $today,
                        $invoice->getOperationDate(),
                        $fields,
                        $snapshot,
                        $scenario,
                        $totals->groups,
                        $invoice->getCurrency(),
                        $totals->netMinor,
                        $totals->taxMinor,
                        $totals->totalMinor,
                        $totals->totalEurMinor,
                        $kind?->verifactuType(),
                        $invoice->getRectificationCause(),
                        $original instanceof Invoice ? [new RectifiedInvoiceRef((string) $invoice->getRectifiedNumber(), $invoice->getRectifiedIssueDate() ?? $today)] : [],
                        $totals->surchargeMinor,
                        $totals->withholdingMinor,
                        $totals->withholdingRateE4,
                        $totals->netEurMinor === null ? null : Rounding::add(Rounding::add($totals->netEurMinor, (int) $totals->taxEurMinor), (int) $totals->surchargeEurMinor),
                    ));
                    if ($status !== VerifactuStatus::Off) {
                        $invoice->markVerifactu($status, $context->now);
                    }
                }
                $this->kit->audit($effects, $context, 'invoice.issued', $invoice->getId(), $number->value, ['series' => $series->key, 'lines' => count($lines), 'type' => $type->value]);
                $effects->event(new InvoiceIssued($context->tenant, $context->actor, $context->now, $invoice->getId(), $number->value, $type, $source, $invoice->getCustomerRef()));
                if ($original instanceof Invoice && $state instanceof Lifecycle) {
                    $kind  = $invoice->getRectificationKind() ?? RectificationKind::Differences;
                    $cause = $invoice->getRectificationCause() ?? RectificationCause::R4;
                    $this->kit->audit($effects, $context, 'invoice.rectified', $invoice->getId(), $number->value, ['original' => $original->getId(), 'original_number' => (string) $original->getNumber(), 'kind' => $kind->value, 'cause' => $cause->value]);
                    $effects->event(new InvoiceRectified($context->tenant, $context->actor, $context->now, $invoice->getId(), $number->value, $original->getId(), (string) $original->getNumber(), $kind, $cause, $state));
                }

                return [$number->value, $invoice->getVersion(), $warnings];
            });
        } catch (DuplicateRowException $e) {
            if (!$e->numberKey) {
                // Another key (an API idempotency key of a concurrent call): not a taken number.
                throw $e;
            }
            $this->auditTaken($context, $invoiceId, $draft->getSeriesKey());

            throw new ConflictException(ConflictException::NUMBER_TAKEN, null, $e, ['reason' => 'series_overlap', 'series' => $draft->getSeriesKey()]);
        } catch (ConflictException $e) {
            if ($e->conflictCode === ConflictException::NUMBER_TAKEN) {
                $this->auditTaken($context, $invoiceId, $e->details['series'] ?? $draft->getSeriesKey());
            }

            throw $e;
        }
        [$number, $version, $warnings] = $issued;
        try {
            $pdf = $this->documents->store($context->tenant, $invoiceId);
        } catch (ConcurrencyConflict $e) {
            throw new ConcurrencyConflict($e->attempts, $e->kind, null, $e, true);
        }

        return new IssueOutcome($invoiceId, $number, $pdf === PdfStatus::Stored || $pdf === PdfStatus::Failed ? $version + 1 : $version, $pdf, warnings: $warnings);
    }

    /**
     * Whether the intra-EU reverse charge applies at the issue (block B, FR-023), under the draft's lock: a valid VIES
     * answer, or a failed one with `confirmViesFailure` (stored as overridden, audited `invoice.vies_overridden` with the
     * status). The answer must not change the draft's scenario silently: a reverse charge that appears (without the
     * confirmation) or disappears answers 422 `INV_016`; a failed answer on a domestic draft keeps the domestic VAT with
     * the warning `vies_invalid` / `vies_unavailable`.
     *
     * @param list<string> $warnings
     *
     * @throws InvalidInputException `INV_016`
     */
    private function reverseCharge(Effects $effects, InvoiceContext $context, Invoice $invoice, ?ViesResult $vies, IssueOptions $options, array &$warnings): bool
    {
        $failed   = $vies instanceof ViesResult && !$vies->isValid();
        $override = $failed && $options->confirmViesFailure;
        $reverse  = ($vies instanceof ViesResult && $vies->isValid()) || $override;
        if ($reverse !== ($invoice->getTaxScenario() === TaxScenario::IntraEuB2b) && (!$reverse || !$options->confirmViesFailure)) {
            throw InvalidInputException::field('confirm_vies_failure', 'error.vies_changed', InvalidInputException::VIES_CHANGED);
        }
        $invoice->recordVies($vies, $override, $context->now);
        if ($vies instanceof ViesResult && $failed) {
            if ($override) {
                $this->kit->audit($effects, $context, 'invoice.vies_overridden', $invoice->getId(), null, ['status' => $vies->status->value]);
            } else {
                $warnings[] = 'vies_' . $vies->status->value;
            }
        }

        return $reverse;
    }

    /**
     * Records the rectifying invoice on its original (locked and re-read in this unit): the original must still be
     * rectifiable and the cumulative limit hold (contract §9b). The rectifying draft is in the original's currency (its
     * draft refuses another), so the limit is per currency by construction.
     *
     * @throws InvalidInputException `INV_014` the limit (a voided original included)
     * @throws ConflictException `INV_002` the original is not rectifiable any more
     */
    private function rectify(Invoice $original, Invoice $rectifying, int $total, InvoiceContext $context): Lifecycle
    {
        if ($original->getLifecycle() === Lifecycle::Voided) {
            throw InvalidInputException::field('lines', 'error.rectification_limit', InvalidInputException::RECTIFICATION_LIMIT);
        }
        try {
            return $original->recordRectification($total, $rectifying->getRectificationKind() === RectificationKind::Full, $context->now);
        } catch (InvoiceLockedException $e) {
            throw new ConflictException(ConflictException::STATE, null, $e);
        }
    }

    /**
     * The customer snapshot re-read through the host's port when the draft references a customer (null: keep the
     * draft's).
     *
     * @throws InvalidInputException the customer is missing or hidden
     */
    private function customer(InvoiceContext $context, Invoice $draft): ?CustomerSnapshot
    {
        $ref = $draft->getCustomerRef();
        if (!$ref instanceof CustomerRef || !$this->customers instanceof InvoiceCustomerProviderInterface) {
            return null;
        }

        return $this->customers->snapshot($context->tenant, $ref) ?? throw InvalidInputException::field('customer', 'error.customer_unknown');
    }

    /**
     * The rate to freeze (null: keep the draft's). A non-euro invoice of a Spanish issuer needs one; an `ecb` rate of
     * another day is re-fetched for the issue date (kept when the port has none).
     *
     * @throws IssuerIncompleteException `missing: [rate]`
     */
    private function rate(IssuerProfile $issuer, Invoice $draft, DateImmutable $today): ?ExchangeRate
    {
        $rate = $draft->getRate();
        if ($draft->getCurrency() === 'EUR' || $issuer->country() !== 'ES') {
            return null;
        }
        if (!$rate instanceof ExchangeRate) {
            throw new IssuerIncompleteException(['rate']);
        }
        if ($rate->source !== 'ecb' || $rate->date->value === $today->value || !$this->exchangeRates instanceof InvoiceExchangeRateProviderInterface) {
            return null;
        }
        try {
            $fresh = $this->exchangeRates->perEur($rate->currency, $today);
        } catch (Throwable) {
            $fresh = null;
        }

        return $fresh instanceof ExchangeRate && $fresh->currency->code === $rate->currency->code ? new ExchangeRate($fresh->currency, $fresh->perEurE6, $fresh->date, 'ecb') : null;
    }

    /**
     * Audits a number taken by an overlapping series (after the rollback).
     */
    private function auditTaken(InvoiceContext $context, string $invoiceId, string $series): void
    {
        $effects = new Effects();
        $this->kit->audit($effects, $context, 'invoice.number_taken', $invoiceId, null, ['series' => $series]);
        $effects->release(null, $this->kit->sink);
    }

    /**
     * Whether the issued invoices of the source (in its currency) plus this one exceed the source's total (Q-IK-22).
     */
    private function overInvoiced(InvoiceContext $context, SourceRef $source, string $currency, int $total, string $id): bool
    {
        $document = null;
        foreach ($this->sources as $provider) {
            if ($provider->type() === $source->type) {
                $document = $provider->document($context->tenant, $source);
                break;
            }
        }
        if (!$document instanceof SourceDocument || $document->currency->code !== $currency) {
            return false;
        }
        $issued = 0;
        foreach ($this->kit->store->bySource($context->tenant, $source) as $other) {
            // An invoice counts its total less its rectifications (0 once voided); pro-formas never count.
            if ($other->getId() !== $id && $other->getLifecycle()->isIssued() && $other->getCurrency() === $currency) {
                $issued += $other->invoicedMinor();
            }
        }

        return $issued + $total > $document->totalMinor;
    }

    /**
     * Whether a rate is one of the catalogue's.
     *
     * @param list<TaxRateOption> $catalogue
     */
    private function inCatalogue(int $rate, array $catalogue): bool
    {
        foreach ($catalogue as $option) {
            if ($option->rateE4 === $rate) {
                return true;
            }
        }

        return false;
    }
}
