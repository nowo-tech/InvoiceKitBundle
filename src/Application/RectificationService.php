<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Input\RectificationInput;
use Nowo\InvoiceKitBundle\Application\Support\Effects;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\LineRules;
use Nowo\InvoiceKitBundle\Application\Support\Pricing;
use Nowo\InvoiceKitBundle\Application\Support\SeriesCatalogue;
use Nowo\InvoiceKitBundle\Application\Support\TaxOptions;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceDraftCreated;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceLine;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxRateCatalogueInterface;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceView;
use Nowo\InvoiceKitBundle\Domain\Tax\LineInput;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Text;

use function count;

/**
 * Rectifying drafts (block B, FR-020). The original is read without a lock (no locking read before the insert of the
 * draft in the same unit; the cumulative limit is checked at the issue under the original's lock). A full rectifying
 * draft copies the original's lines with the unit prices and amount discounts negated (rounding is symmetric, so its
 * totals are exactly the original's negated); one by differences takes the typed lines. The draft keeps the original's
 * customer, currency, rate, VIES answer, withholding rate, recargo choice and tax scenario. Stateless.
 */
final readonly class RectificationService implements RectificationServiceInterface
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private KitSupport $kit,
        private SeriesCatalogue $series,
        private InvoiceIssuerProviderInterface $issuers,
        private InvoiceTaxRateCatalogueInterface $rates,
        private int $maxLines = 500,
    ) {
    }

    /**
     * A copy bound to another caller for one call (the API and MCP operations).
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($this->kit->as($caller), $this->series, $this->issuers, $this->rates, $this->maxLines);
    }

    /**
     * {@inheritDoc}
     */
    public function createDraft(InvoiceId $original, RectificationInput $input): InvoiceView
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        if ($input->kind === RectificationKind::Full && $input->lines !== null && $input->lines !== []) {
            throw InvalidInputException::field('lines', 'error.rectifying_full_lines');
        }
        if ($input->customerNotes !== null && !Text::isText($input->customerNotes, 5000)) {
            throw InvalidInputException::field('customer_notes', 'error.text');
        }
        $issuer = $this->issuers->issuerOf($context->tenant);
        $series = $this->series->resolve($context->tenant, DocumentType::Rectifying, $input->seriesKey);
        /** @var array{0: Invoice, 1: list<InvoiceLine>} $read */
        $read             = $this->kit->runner->read(fn (): array => [$this->kit->invoice($context, $original->value), $this->kit->store->lines($context->tenant, $original->value)]);
        [$source, $lines] = $read;
        if ($source->getDocumentType() !== DocumentType::Invoice) {
            throw InvalidInputException::field('invoice', 'error.not_rectifiable', InvalidInputException::NOT_RECTIFIABLE);
        }
        if ($source->getLifecycle() === Lifecycle::Voided) {
            throw InvalidInputException::field('invoice', 'error.rectification_limit', InvalidInputException::RECTIFICATION_LIMIT);
        }
        if (!$source->allows(InvoiceAction::Rectify)) {
            throw new ConflictException(ConflictException::STATE);
        }
        // A full rectifying invoice negates the whole original: only of an original never rectified (checked again
        // under the original's lock at the issue).
        if ($input->kind === RectificationKind::Full && !$source->isFullyRectifiable()) {
            throw InvalidInputException::field('kind', 'error.rectification_full_partial', InvalidInputException::RECTIFICATION_LIMIT);
        }
        // The original's catalogue (the rates it was issued with), not today's.
        $country   = $issuer?->country();
        $catalogue = $country === null ? [] : $this->rates->rates($country, $source->getIssueDate() ?? $context->today());
        if ($input->lines !== null) {
            LineRules::check($input->lines, $this->maxLines, $catalogue);
        }
        // Each line as the calculator sees it, with its texts and references: description, exemption reason, product,
        // SKU, source line.
        $typed = [];
        $texts = [];
        if ($input->kind === RectificationKind::Full) {
            foreach ($lines as $line) {
                $typed[] = $this->negated($line);
                $texts[] = [$line->getDescription(), $line->getExemptionReason(), $line->getProductRef(), $line->getSku(), $line->getSourceLineRef()];
            }
        } else {
            foreach ($input->lines ?? [] as $line) {
                $typed[] = LineRules::input($line);
                $texts[] = [$line->description, $line->exemptionReason, $line->productRef, $line->sku, $line->sourceLineRef];
            }
        }

        return $this->kit->write($context, function (Effects $effects) use ($context, $input, $source, $issuer, $catalogue, $series, $typed, $texts): InvoiceView { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $id      = $this->kit->ids->next();
            $invoice = new Invoice($id, $context->tenant->value, DocumentType::Rectifying->value, $series->key, $series->label, $source->getCurrency(), $source->getCurrencyExponent(), $source->getLocale(), $context->actor->value, $context->now);
            $invoice->changeCustomer($source->getCustomerRef(), $source->getCustomer(), $context->now);
            $invoice->changeHeader($source->getCurrency(), $source->getCurrencyExponent(), $source->getLocale(), $source->getOperationDate(), null, null, $input->customerNotes, $context->now);
            $invoice->changeRate($source->getRate(), $context->now);
            // The original's withholding rate as it was applied (0: none, never the issuer's current default).
            $invoice->changeTaxChoices($source->getWithholdingRateE4() ?? 0, $source->appliesRecargo(), $context->now);
            $invoice->recordVies($source->getVies(), $source->isViesOverridden(), $context->now);
            $invoice->markRectifying($source->getId(), (string) $source->getNumber(), $source->getIssueDate() ?? $context->today(), $input->kind, $input->cause, $source->getTaxScenario(), $context->now);
            $this->kit->store->add($invoice); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
            [$scenario, , $totals] = Pricing::price($issuer?->country(), $source->getCustomer()?->address, $typed, $source->getCurrency(), $source->getCurrencyExponent(), $source->getRate(), TaxOptions::of($invoice, $issuer, $catalogue));
            foreach ($typed as $n => $line) {
                [$text, $reason, $product, $sku, $ref] = $texts[$n];
                $this->kit->store->add(new InvoiceLine($this->kit->ids->next(), $context->tenant->value, $id, $n, $text, $line->quantityE4, $line->unitPriceMinor, $totals->lineBases[$n], $line->category, $line->taxRateE4, $line->supplyKind, $line->discountPercentE4, $line->discountMinor, $line->exemptionCode, $line->category === TaxCategory::Exempt ? $reason : null, $line->surchargeRateE4, $line->subjectToWithholding, $product, $sku, $ref)); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
            }
            $invoice->retotal($scenario, $totals, $context->now);
            $this->kit->audit($effects, $context, 'invoice.draft.created', $id, null, ['lines' => count($typed), 'source' => false, 'type' => DocumentType::Rectifying->value]);
            $effects->event(new InvoiceDraftCreated($context->tenant, $context->actor, $context->now, $id, null));

            return InvoiceReader::view($invoice, $context->today());
        });
    }

    /**
     * The calculator's line of an original's line with its unit price and amount discount negated.
     */
    private function negated(InvoiceLine $line): LineInput
    {
        $discount = $line->getDiscountMinor();

        return new LineInput($line->getQuantityE4(), -$line->getUnitPriceMinor(), $line->getTaxRateE4(), $line->getTaxCategory(), $line->getDiscountPercentE4(), $discount === null ? null : -$discount, $line->getSurchargeRateE4(), $line->getExemptionCode(), $line->isSubjectToWithholding(), $line->getSupplyKind());
    }
}
