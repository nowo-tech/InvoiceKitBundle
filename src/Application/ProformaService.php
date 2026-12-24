<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Support\Effects;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Application\Support\Pricing;
use Nowo\InvoiceKitBundle\Application\Support\SeriesCatalogue;
use Nowo\InvoiceKitBundle\Application\Support\TaxOptions;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Event\InvoiceDraftCreated;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceLine;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxRateCatalogueInterface;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceView;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;

use function count;

/**
 * Pro-formas after their issue (block B, FR-022). Conversion inserts the invoice draft first (its lines copied as typed,
 * priced again under the issuer's current rules) and only then locks the pro-forma, re-checks that it is still issued
 * and moves it to `converted`: no locking read before an insert in the same unit, and a concurrent conversion waits on
 * the lock and is refused (its insert rolled back). Audited `invoice.draft.created` (type `invoice`, `proforma: true`)
 * and `invoice.proforma.converted`; a withdrawal `invoice.proforma.withdrawn`. Stateless.
 */
final readonly class ProformaService implements ProformaServiceInterface
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private KitSupport $kit,
        private SeriesCatalogue $series,
        private InvoiceIssuerProviderInterface $issuers,
        private InvoiceTaxRateCatalogueInterface $rates,
    ) {
    }

    /**
     * A copy bound to another caller for one call (the API and MCP operations).
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($this->kit->as($caller), $this->series, $this->issuers, $this->rates);
    }

    /**
     * {@inheritDoc}
     */
    public function convertToInvoice(InvoiceId $proforma): InvoiceView
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        /** @var array{0: Invoice, 1: list<InvoiceLine>} $read */
        $read             = $this->kit->runner->read(fn (): array => [$this->kit->invoice($context, $proforma->value), $this->kit->store->lines($context->tenant, $proforma->value)]);
        [$source, $lines] = $read;
        if (!$source->allows(InvoiceAction::Convert)) {
            throw new ConflictException(ConflictException::STATE);
        }
        $series    = $this->series->resolve($context->tenant, DocumentType::Invoice, null);
        $issuer    = $this->issuers->issuerOf($context->tenant);
        $country   = $issuer?->country();
        $catalogue = $country === null ? [] : $this->rates->rates($country, $context->today());

        return $this->kit->write($context, function (Effects $effects) use ($context, $source, $lines, $series, $issuer, $catalogue): InvoiceView { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $id      = $this->kit->ids->next();
            $invoice = new Invoice($id, $context->tenant->value, DocumentType::Invoice->value, $series->key, $series->label, $source->getCurrency(), $source->getCurrencyExponent(), $source->getLocale(), $context->actor->value, $context->now, $source->getSource());
            $invoice->changeCustomer($source->getCustomerRef(), $source->getCustomer(), $context->now);
            $invoice->changeHeader($source->getCurrency(), $source->getCurrencyExponent(), $source->getLocale(), $source->getOperationDate(), $context->today()->plusDays($issuer->paymentTermsDays ?? 30), $source->getPaymentTerms(), $source->getCustomerNotes(), $context->now);
            $invoice->changeRate($source->getRate(), $context->now);
            $invoice->changeTaxChoices($source->getWithholdingChoiceE4(), $source->getRecargoOverride(), $context->now);
            $invoice->recordVies($source->getVies(), false, $context->now);
            $invoice->linkProforma($source->getId(), $context->now);
            $this->kit->store->add($invoice); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
            $inputs = [];
            foreach ($lines as $line) {
                $inputs[] = $line->toInput();
            }
            [$scenario, , $totals] = Pricing::price($issuer?->country(), $source->getCustomer()?->address, $inputs, $source->getCurrency(), $source->getCurrencyExponent(), $source->getRate(), TaxOptions::of($invoice, $issuer, $catalogue));
            foreach ($lines as $n => $line) {
                $this->kit->store->add(new InvoiceLine($this->kit->ids->next(), $context->tenant->value, $id, $n, $line->getDescription(), $line->getQuantityE4(), $line->getUnitPriceMinor(), $totals->lineBases[$n], $line->getTaxCategory(), $line->getTaxRateE4(), $line->getSupplyKind(), $line->getDiscountPercentE4(), $line->getDiscountMinor(), $line->getExemptionCode(), $line->getExemptionReason(), $line->getSurchargeRateE4(), $line->isSubjectToWithholding(), $line->getProductRef(), $line->getSku(), $line->getSourceLineRef())); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
            }
            $invoice->retotal($scenario, $totals, $context->now);
            // The insert first, then the pro-forma's lock and its re-check (a concurrent conversion waits here).
            $this->kit->store->flush();
            $locked = $this->kit->invoice($context, $source->getId(), true);
            if (!$locked->allows(InvoiceAction::Convert)) {
                throw new ConflictException(ConflictException::STATE);
            }
            $locked->markConverted($id, $context->now);
            $this->kit->audit($effects, $context, 'invoice.draft.created', $id, null, ['lines' => count($lines), 'source' => $source->getSource() !== null, 'type' => DocumentType::Invoice->value, 'proforma' => true]);
            $this->kit->audit($effects, $context, 'invoice.proforma.converted', $locked->getId(), $locked->getNumber(), ['invoice' => $id]);
            $effects->event(new InvoiceDraftCreated($context->tenant, $context->actor, $context->now, $id, $source->getSource()));

            return InvoiceReader::view($invoice, $context->today());
        });
    }

    /**
     * {@inheritDoc}
     */
    public function withdraw(InvoiceId $proforma): void
    {
        $context = $this->kit->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $this->kit->write($context, function (Effects $effects) use ($context, $proforma): void { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $invoice = $this->kit->invoice($context, $proforma->value, true);
            if (!$invoice->allows(InvoiceAction::Withdraw)) {
                throw new ConflictException(ConflictException::STATE);
            }
            $invoice->withdraw($context->now);
            $this->kit->audit($effects, $context, 'invoice.proforma.withdrawn', $invoice->getId(), $invoice->getNumber());
        });
    }
}
