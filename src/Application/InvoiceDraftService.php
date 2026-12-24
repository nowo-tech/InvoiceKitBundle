<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceRateLimiterInterface;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceTextsInterface;
use Nowo\InvoiceKitBundle\Application\Support\DocumentBuilder;
use Nowo\InvoiceKitBundle\Application\Support\Effects;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\LineRules;
use Nowo\InvoiceKitBundle\Application\Support\Pricing;
use Nowo\InvoiceKitBundle\Application\Support\SeriesCatalogue;
use Nowo\InvoiceKitBundle\Application\Support\TaxOptions;
use Nowo\InvoiceKitBundle\Application\Support\ViesCheck;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Enum\RenderMode;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceDraftCreated;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceDraftDeleted;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceLine;
use Nowo\InvoiceKitBundle\Domain\Numbering\NumberFormat;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceBrandProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceCustomerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentRendererInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceExchangeRateProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSourceProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxRateCatalogueInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceViesCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxRuleResolver;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceLine;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TaxRateOption;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Domain\Value\Text;
use Throwable;

use function count;
use function in_array;

/**
 * Drafts (contract §6, FR-005 / FR-006): every write is one unit; the draft is locked `FOR UPDATE` and its version
 * compared before an edit or a delete; lines are replaced as a set and the totals always recomputed by the calculator
 * under the scenario of the issuer and the customer. Stateless.
 *
 * Block B: pro-forma drafts (`DraftInput::$type`); the VIES check of an EU business customer of another member state on
 * every create and edit (outside the unit; the answer stored on the draft: valid ⇒ reverse charge); the withholding rate
 * and the recargo choice; a rectifying draft keeps its original's customer, currency, rate and tax choices (422
 * `error.rectifying_fixed`), and a full one its lines (422 `error.rectifying_full_lines`). Draft lines are stored as
 * typed (category, rate, exemption, withholding flag); the scenario's rules and the recargo are applied when priced and
 * written onto the lines at the issue.
 */
final readonly class InvoiceDraftService implements InvoiceDraftServiceInterface
{
    /**
     * @param iterable<InvoiceSourceProviderInterface> $sources
     */
    public function __construct(
        private KitSupport $kit,
        private SeriesCatalogue $series,
        private InvoiceIssuerProviderInterface $issuers,
        private InvoiceTaxRateCatalogueInterface $rates,
        private InvoiceTextsInterface $texts,
        private InvoiceBrandProviderInterface $brands,
        private iterable $sources = [],
        private ?InvoiceCustomerProviderInterface $customers = null,
        private ?InvoiceExchangeRateProviderInterface $exchangeRates = null,
        private ?InvoiceDocumentRendererInterface $renderer = null,
        private string $defaultCurrency = 'EUR',
        private string $defaultLocale = 'en',
        private int $maxLines = 500,
        private ?InvoiceViesCheckerInterface $vies = null,
    ) {
    }

    /**
     * A copy bound to another caller for one call.
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($this->kit->as($caller), $this->series, $this->issuers, $this->rates, $this->texts, $this->brands, $this->sources, $this->customers, $this->exchangeRates, $this->renderer, $this->defaultCurrency, $this->defaultLocale, $this->maxLines, $this->vies);
    }

    /**
     * {@inheritDoc}
     */
    public function createBlank(DraftInput $input): string
    {
        return $this->create($input, null);
    }

    /**
     * {@inheritDoc}
     */
    public function createFromSource(SourceRef $source, ?DraftInput $overrides = null): string
    {
        $context  = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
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
        $o     = $overrides ?? new DraftInput();
        $lines = [];
        foreach ($document->lines as $line) {
            $lines[] = $this->fromSource($line);
        }

        return $this->create(new DraftInput(
            $o->customer,
            $o->customerRef ?? ($o->customer instanceof CustomerSnapshot ? null : $document->customer),
            $o->seriesKey,
            $o->currency ?? $document->currency->code,
            $o->locale,
            $o->operationDate,
            $o->dueDate,
            $o->paymentTerms,
            $o->customerNotes,
            $o->internalNotes,
            $o->rate,
            $o->lines ?? $lines,
            $o->type,
            withholdingRate: $o->withholdingRate,
            recargo: $o->recargo,
        ), $source);
    }

    /**
     * {@inheritDoc}
     */
    public function update(string $invoiceId, DraftInput $input, int $expectedVersion): int
    {
        $context  = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $issuer   = $this->issuers->issuerOf($context->tenant);
        $customer = $this->customer($context->tenant, $input);
        /** @var Invoice $current */
        $current    = $this->kit->runner->read(fn (): Invoice => $this->kit->invoice($context, $invoiceId));
        $rectifying = $current->getDocumentType() === DocumentType::Rectifying;
        if ($rectifying) {
            $this->checkRectifying($input, $current);
        }
        $this->check($input, $issuer, $context, $current);
        // The VIES answer of the customer the draft will have (outside the unit: external I/O never runs under a lock).
        $vies = $rectifying ? false : ViesCheck::run($this->vies, $issuer?->country(), $customer === false ? $current->getCustomer() : $customer, $context->now);

        return $this->kit->write($context, function (Effects $effects) use ($context, $invoiceId, $input, $expectedVersion, $issuer, $customer, $vies): int { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $invoice = $this->kit->draft($context, $invoiceId, $expectedVersion);
            if ($input->seriesKey !== null && $input->seriesKey !== $invoice->getSeriesKey()) {
                $series = $this->series->resolve($context->tenant, $invoice->getDocumentType(), $input->seriesKey);
                $invoice->changeSeries($series->key, $series->label, $context->now);
            }
            if ($customer !== false) {
                $invoice->changeCustomer($input->customerRef, $customer, $context->now);
            }
            if ($vies !== false) {
                $invoice->recordVies($vies, false, $context->now);
            }
            if ($input->withholdingRate instanceof Percent || $input->recargo !== null) {
                $invoice->changeTaxChoices($input->withholdingRate->e4 ?? $invoice->getWithholdingChoiceE4(), $input->recargo ?? $invoice->getRecargoOverride(), $context->now);
            }
            $currency = $input->currency === null ? Currency::of($invoice->getCurrency()) : Currency::of($input->currency);
            if ($input->lines === null && $currency->exponent !== $invoice->getCurrencyExponent() && $this->kit->store->lines($context->tenant, $invoice->getId()) !== []) {
                // The stored lines are minor units of the old currency: never read them at another exponent.
                throw InvalidInputException::field('currency', 'error.currency_lines');
            }
            $invoice->changeHeader(
                $currency->code,
                $currency->exponent,
                $input->locale ?? $invoice->getLocale(),
                $input->clearOperationDate ? null : ($input->operationDate ?? $invoice->getOperationDate()),
                $input->dueDate ?? $invoice->getDueDate(),
                $input->paymentTerms ?? $invoice->getPaymentTerms(),
                $input->customerNotes ?? $invoice->getCustomerNotes(),
                $context->now,
            );
            if ($input->internalNotes !== null) {
                $invoice->changeInternalNotes($input->internalNotes === '' ? null : $input->internalNotes, $context->now);
            }
            if ($input->clearRate || $input->rate instanceof ExchangeRate || $input->currency !== null) {
                $this->applyRate($effects, $context, $invoice, $input->clearRate ? null : $this->rate($input->rate, $currency, $context));
            }
            $this->kit->store->flush();
            if ($input->lines !== null) {
                $this->kit->store->deleteLines($context->tenant, $invoice->getId());
                $this->kit->store->flush();
            }
            $this->price($context, $invoice, $issuer, $input->lines);
            $this->kit->audit($effects, $context, 'invoice.draft.updated', $invoice->getId(), null, ['lines' => $input->lines === null ? -1 : count($input->lines)]);

            return $invoice->getVersion();
        });
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $invoiceId, int $expectedVersion): void
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $this->kit->write($context, function (Effects $effects) use ($context, $invoiceId, $expectedVersion): void { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $invoice = $this->kit->draft($context, $invoiceId, $expectedVersion);
            $this->kit->store->deleteLines($context->tenant, $invoice->getId());
            $this->kit->store->remove($invoice); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
            $this->kit->audit($effects, $context, 'invoice.draft.deleted', $invoice->getId());
            $effects->event(new InvoiceDraftDeleted($context->tenant, $context->actor, $context->now, $invoice->getId()));
        });
    }

    /**
     * {@inheritDoc}
     */
    public function previewNumber(DocumentType $type, ?string $seriesKey): ?string
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        try {
            $series = $this->series->resolve($context->tenant, $type, $seriesKey);
        } catch (InvalidInputException) {
            return null;
        }
        $today = $context->today();

        return $this->kit->runner->read(fn (): string => NumberFormat::render($series->format, $today, $this->kit->store->peekValue($context->tenant, $type, $series->key, NumberFormat::scope($series->format, $today, $series->key)), $series->key));
    }

    /**
     * {@inheritDoc}
     */
    public function previewPdf(string $invoiceId): RenderedPdf
    {
        $context  = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $renderer = $this->renderer ?? throw new NotAvailableException();
        $this->kit->limit($context, InvoiceRateLimiterInterface::PREVIEW);
        /** @var array{0: Invoice, 1: list<InvoiceLine>} $read */
        $read = $this->kit->runner->read(function () use ($context, $invoiceId): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $invoice = $this->kit->invoice($context, $invoiceId);
            if (!$invoice->allows(InvoiceAction::Preview)) {
                throw new ConflictException(ConflictException::STATE);
            }

            return [$invoice, $this->kit->store->lines($context->tenant, $invoiceId)];
        });
        [$invoice, $lines] = $read;
        $issuer            = $this->issuers->issuerOf($context->tenant) ?? new IssuerProfile(null, null, null);
        $customer          = $invoice->getCustomer();
        $locale            = $customer->locale ?? $invoice->getLocale();
        $inputs            = [];
        foreach ($lines as $line) {
            $inputs[] = $line->toInput();
        }
        [$scenario, $applied, $totals] = Pricing::price($issuer->country(), $customer?->address, $inputs, $invoice->getCurrency(), $invoice->getCurrencyExponent(), $invoice->getRate(), TaxOptions::of($invoice, $issuer, $this->catalogue($issuer, $context, $invoice)));
        $mentions                      = [];
        foreach (TaxRuleResolver::mentions($scenario, $applied, $issuer->country()) as $key) {
            $mentions[] = $this->texts->translate($key, [], $locale);
        }
        $document = DocumentBuilder::build($invoice, $lines, $totals->groups, $issuer, $customer, $locale, $mentions);
        try {
            return $renderer->render($document, $this->brands->brandOf($context->tenant), RenderMode::Draft);
        } catch (Throwable $e) {
            throw new NotAvailableException($e);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function changeInternalNotes(string $invoiceId, ?string $notes, int $expectedVersion): int
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        if ($notes !== null && !Text::isText($notes, 10000)) {
            throw InvalidInputException::field('internal_notes', 'error.text');
        }

        return $this->kit->write($context, function (Effects $effects) use ($context, $invoiceId, $notes, $expectedVersion): int { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $invoice = $this->kit->invoice($context, $invoiceId, true);
            if ($invoice->getVersion() !== $expectedVersion) {
                throw new ConflictException(ConflictException::STALE);
            }
            $invoice->changeInternalNotes($notes === '' ? null : $notes, $context->now);
            $this->kit->audit($effects, $context, 'invoice.notes.updated', $invoice->getId(), $invoice->getNumber());

            return $invoice->getVersion();
        });
    }

    /**
     * Creates a draft (blank or from a source).
     */
    private function create(DraftInput $input, ?SourceRef $source): string
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        if ($input->type !== DocumentType::Invoice && $input->type !== DocumentType::Proforma) {
            throw InvalidInputException::field('type', 'error.document_type');
        }
        $issuer   = $this->issuers->issuerOf($context->tenant);
        $customer = $this->customer($context->tenant, $input);
        $this->check($input, $issuer, $context);
        $series   = $this->series->resolve($context->tenant, $input->type, $input->seriesKey);
        $currency = Currency::of($input->currency ?? $this->defaultCurrency);
        $snapshot = $customer === false ? null : $customer;
        $vies     = ViesCheck::run($this->vies, $issuer?->country(), $snapshot, $context->now);

        return $this->kit->write($context, function (Effects $effects) use ($context, $input, $source, $issuer, $snapshot, $series, $currency, $vies): string { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $id      = $this->kit->ids->next();
            $locale  = $input->locale ?? $snapshot->locale ?? $this->defaultLocale;
            $invoice = new Invoice($id, $context->tenant->value, $input->type->value, $series->key, $series->label, $currency->code, $currency->exponent, $locale, $context->actor->value, $context->now, $source);
            $due     = $input->dueDate ?? $context->today()->plusDays($issuer->paymentTermsDays ?? 30);
            $invoice->changeCustomer($input->customerRef, $snapshot, $context->now);
            $invoice->changeHeader($currency->code, $currency->exponent, $locale, $input->operationDate, $due, $input->paymentTerms, $input->customerNotes ?? $issuer?->defaultNotes, $context->now);
            $invoice->changeTaxChoices($input->withholdingRate?->e4, $input->recargo, $context->now);
            $invoice->recordVies($vies, false, $context->now);
            if ($input->internalNotes !== null && $input->internalNotes !== '') {
                $invoice->changeInternalNotes($input->internalNotes, $context->now);
            }
            $this->kit->store->add($invoice); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
            $this->applyRate($effects, $context, $invoice, $this->rate($input->rate, $currency, $context));
            $this->price($context, $invoice, $issuer, $input->lines ?? []);
            $this->kit->audit($effects, $context, 'invoice.draft.created', $id, null, ['lines' => count($input->lines ?? []), 'source' => $source instanceof SourceRef, 'type' => $input->type->value]);
            $effects->event(new InvoiceDraftCreated($context->tenant, $context->actor, $context->now, $id, $source));

            return $id;
        });
    }

    /**
     * Writes the new lines (when given, as typed) and stores the recomputed totals.
     *
     * @param list<DraftLineInput>|null $lines null: keep the stored lines
     */
    private function price(InvoiceContext $context, Invoice $invoice, ?IssuerProfile $issuer, ?array $lines): void
    {
        $inputs = [];
        if ($lines === null) {
            foreach ($this->kit->store->lines($context->tenant, $invoice->getId()) as $line) {
                $inputs[] = $line->toInput();
            }
        } else {
            foreach ($lines as $line) {
                $inputs[] = LineRules::input($line);
            }
        }
        [$scenario, , $totals] = Pricing::price($issuer?->country(), $invoice->getCustomer()?->address, $inputs, $invoice->getCurrency(), $invoice->getCurrencyExponent(), $invoice->getRate(), TaxOptions::of($invoice, $issuer, $this->catalogue($issuer, $context, $invoice)));
        if ($lines !== null) {
            foreach ($lines as $n => $line) {
                $t = $inputs[$n];
                $this->kit->store->add(new InvoiceLine($this->kit->ids->next(), $context->tenant->value, $invoice->getId(), $n, $line->description, $line->quantityE4, $line->unitPriceMinor, $totals->lineBases[$n], $t->category, $t->taxRateE4, $line->supplyKind, $line->discountPercentE4, $line->discountMinor, $t->exemptionCode, $t->category === TaxCategory::Exempt ? $line->exemptionReason : null, 0, $line->subjectToWithholding, $line->productRef, $line->sku, $line->sourceLineRef)); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
            }
        }
        $invoice->retotal($scenario, $totals, $context->now);
    }

    /**
     * The issuer country's rate catalogue (empty without an issuer country: any rate, no recargo), on the date that
     * prices `$invoice` (a rectifying invoice: its original's issue date; else today).
     *
     * @return list<TaxRateOption>
     */
    private function catalogue(?IssuerProfile $issuer, InvoiceContext $context, ?Invoice $invoice = null): array
    {
        $country = $issuer?->country();
        $today   = $context->today();

        return $country === null ? [] : $this->rates->rates($country, $invoice instanceof Invoice ? TaxOptions::catalogueDate($invoice, $today) : $today);
    }

    /**
     * Refuses the changes a rectifying draft does not take: its customer, currency, rate and tax choices are the
     * original's, and a full one's lines are the original's negated.
     *
     * @throws InvalidInputException
     */
    private function checkRectifying(DraftInput $input, Invoice $draft): void
    {
        if ($input->customer instanceof CustomerSnapshot || $input->customerRef instanceof CustomerRef || $input->currency !== null || $input->rate instanceof ExchangeRate || $input->clearRate || $input->withholdingRate instanceof Percent || $input->recargo !== null) {
            throw InvalidInputException::field('customer', 'error.rectifying_fixed');
        }
        if ($input->lines !== null && $draft->getRectificationKind() === RectificationKind::Full) {
            throw InvalidInputException::field('lines', 'error.rectifying_full_lines');
        }
    }

    /**
     * Checks the input before any unit.
     *
     * @throws InvalidInputException
     */
    private function check(DraftInput $input, ?IssuerProfile $issuer, InvoiceContext $context, ?Invoice $current = null): void
    {
        $errors = [];
        if ($input->currency !== null && !Currency::isKnown($input->currency)) {
            $errors['currency'] = 'error.currency';
        }
        if ($input->locale !== null && !in_array($input->locale, CustomerSnapshot::LOCALES, true)) {
            $errors['locale'] = 'error.locale';
        }
        foreach (['paymentTerms' => ['payment_terms', 500], 'customerNotes' => ['customer_notes', 5000], 'internalNotes' => ['internal_notes', 10000]] as $field => [$name, $max]) {
            $value = $input->{$field};
            if ($value !== null && !Text::isText($value, $max)) {
                $errors[$name] = 'error.text';
            }
        }
        if ($input->rate instanceof ExchangeRate && $input->currency !== null && $input->rate->currency->code !== $input->currency) {
            $errors['rate'] = 'error.rate_currency';
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
        if ($input->lines !== null) {
            LineRules::check($input->lines, $this->maxLines, $this->catalogue($issuer, $context, $current));
        }
    }

    /**
     * The customer snapshot of the input: typed, from the host's customer port, or false when the input leaves it
     * unchanged.
     *
     * @throws InvalidInputException `customer` unknown
     */
    private function customer(TenantRef $tenant, DraftInput $input): CustomerSnapshot|false
    {
        if ($input->customer instanceof CustomerSnapshot) {
            return $input->customer;
        }
        if (!$input->customerRef instanceof CustomerRef) {
            return false;
        }
        $snapshot = $this->customers?->snapshot($tenant, $input->customerRef);

        return $snapshot ?? throw InvalidInputException::field('customer', 'error.customer_unknown');
    }

    /**
     * The exchange rate of a non-euro draft: the typed one (always `manual`), else the host's rate of today (always
     * `ecb`), else none.
     */
    private function rate(?ExchangeRate $typed, Currency $currency, InvoiceContext $context): ?ExchangeRate
    {
        if ($currency->code === 'EUR') {
            return null;
        }
        if ($typed instanceof ExchangeRate) {
            return $typed->currency->code === $currency->code ? new ExchangeRate($typed->currency, $typed->perEurE6, $typed->date, 'manual') : null;
        }
        try {
            $rate = $this->exchangeRates?->perEur($currency, $context->today());
        } catch (Throwable) {
            $rate = null;
        }

        return $rate instanceof ExchangeRate && $rate->currency->code === $currency->code ? new ExchangeRate($rate->currency, $rate->perEurE6, $rate->date, 'ecb') : null;
    }

    /**
     * Sets the draft's rate and audits its source (never its value).
     */
    private function applyRate(Effects $effects, InvoiceContext $context, Invoice $invoice, ?ExchangeRate $rate): void
    {
        $invoice->changeRate($rate, $context->now);
        if ($rate instanceof ExchangeRate) {
            $this->kit->audit($effects, $context, 'invoice.rate.set', $invoice->getId(), null, ['source' => $rate->source, 'currency' => $rate->currency->code]);
        }
    }

    /**
     * A draft line of a source line.
     */
    private function fromSource(SourceLine $line): DraftLineInput
    {
        return new DraftLineInput($line->description, $line->quantityE4, $line->unitPriceMinor, $line->taxRateE4, $line->taxCategory, $line->supplyKind, $line->discountPercentE4, $line->discountMinor, $line->exemptionCode, $line->exemptionCode instanceof ExemptionCode ? $line->exemptionCode->value : null, $line->productRef, $line->sku, $line->sourceLineRef);
    }
}
