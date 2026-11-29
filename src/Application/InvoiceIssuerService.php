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
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceIssued;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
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
use Nowo\InvoiceKitBundle\Domain\Read\IssuedInvoiceRecord;
use Nowo\InvoiceKitBundle\Domain\Read\IssueOutcome;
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
    ) {
    }

    /**
     * A copy bound to another caller for one call.
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($this->kit->as($caller), $this->series, $this->issuers, $this->rates, $this->box, $this->texts, $this->documents, $this->sources, $this->customers, $this->exchangeRates, $this->participant);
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
        $draft     = $this->kit->runner->read(fn (): Invoice => $this->kit->invoice($context, $invoiceId));
        $customer  = $this->customer($context, $draft);
        $rate      = $this->rate($issuer, $draft, $today);
        $country   = (string) $issuer->country();
        $catalogue = $this->rates->rates($country, $today);
        $sealed    = $issuer->iban instanceof Iban ? $this->box->seal($issuer->iban->value, new SecretContext($context->tenant, DocumentService::SNAPSHOT_IBAN_PURPOSE)) : null;
        try {
            /** @var array{0: string, 1: int, 2: list<string>} $issued */
            $issued = $this->kit->write($context, function (Effects $effects) use ($context, $invoiceId, $expectedVersion, $issuer, $catalogue, $sealed, $options, $customer, $rate, $today): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
                $warnings = [];
                $invoice  = $this->kit->draft($context, $invoiceId, $expectedVersion);
                if ($customer instanceof CustomerSnapshot) {
                    $invoice->changeCustomer($invoice->getCustomerRef(), $customer, $context->now);
                }
                if ($rate instanceof ExchangeRate) {
                    $invoice->changeRate($rate, $context->now);
                    $this->kit->audit($effects, $context, 'invoice.rate.set', $invoice->getId(), null, ['source' => $rate->source, 'currency' => $rate->currency->code]);
                }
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
                    if ($catalogue !== [] && $input->category === TaxCategory::Standard && !$this->inCatalogue($input->taxRateE4, $catalogue)) {
                        $errors['lines.' . $n . '.tax_rate'] = 'error.tax_rate_unknown';
                    }
                }
                if ($errors !== [] || !$snapshot instanceof CustomerSnapshot) {
                    throw new InvalidInputException($errors);
                }
                $series                        = $this->series->resolve($context->tenant, $invoice->getDocumentType(), $invoice->getSeriesKey());
                [$scenario, $applied, $totals] = Pricing::price($issuer->country(), $snapshot->address, $inputs, $invoice->getCurrency(), $invoice->getCurrencyExponent(), $invoice->getRate());
                if ($totals->totalMinor < 0) {
                    throw InvalidInputException::field('lines', 'error.negative_total');
                }
                $source = $invoice->getSource();
                if ($source instanceof SourceRef && $this->overInvoiced($context, $source, $invoice->getCurrency(), $totals->totalMinor, $invoice->getId())) {
                    if (!$options->confirmOverInvoicing) {
                        throw InvalidInputException::field('confirm_over_invoicing', 'error.over_invoicing');
                    }
                    $warnings[] = 'over_invoicing';
                    $this->kit->audit($effects, $context, 'invoice.over_invoicing_confirmed', $invoice->getId());
                }
                $value = $this->kit->store->nextValue($context->tenant, $invoice->getDocumentType(), $series->key, NumberFormat::scope($series->format, $today, $series->key), $today);
                if ($value === null) {
                    throw new ConflictException(ConflictException::CHRONOLOGY, null, null, ['series' => $series->key]);
                }
                $number = NumberFormat::number($series->format, $today, $value, $series->key);
                if ($this->kit->store->numberTaken($context->tenant, $number->value)) {
                    throw new ConflictException(ConflictException::NUMBER_TAKEN, null, null, ['reason' => 'series_overlap', 'series' => $series->key]);
                }
                $locale   = $snapshot->locale ?? $invoice->getLocale();
                $mentions = [];
                foreach (TaxRuleResolver::mentions($scenario, $applied) as $key) {
                    $mentions[] = $this->texts->translate($key, [], $locale);
                }
                $fields = IssuerSnapshot::fields($issuer);
                $invoice->issue($number, $series, $today, $context->actor->value, $fields, $sealed, $mentions === [] ? null : implode("\n", $mentions), $scenario, $totals, $context->now);
                foreach ($totals->groups as $group) {
                    $this->kit->store->add(new InvoiceTaxGroup($invoice->getId(), $context->tenant->value, $group->key, $group)); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
                }
                if ($this->participant instanceof InvoiceIssueParticipantInterface) {
                    $status = $this->participant->participate(new IssuedInvoiceRecord($context->tenant, $invoice->getId(), $invoice->getDocumentType(), $number->value, $series->key, $today, $invoice->getOperationDate(), $fields, $snapshot, $scenario, $totals->groups, $invoice->getCurrency(), $totals->netMinor, $totals->taxMinor, $totals->totalMinor, $totals->totalEurMinor));
                    if ($status !== VerifactuStatus::Off) {
                        $invoice->markVerifactu($status, $context->now);
                    }
                }
                $this->kit->audit($effects, $context, 'invoice.issued', $invoice->getId(), $number->value, ['series' => $series->key, 'lines' => count($lines)]);
                $effects->event(new InvoiceIssued($context->tenant, $context->actor, $context->now, $invoice->getId(), $number->value, $invoice->getDocumentType(), $source, $invoice->getCustomerRef()));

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
            if ($other->getId() !== $id && $other->getLifecycle()->isIssued() && $other->getCurrency() === $currency) {
                $issued += $other->getTotalMinor();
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
