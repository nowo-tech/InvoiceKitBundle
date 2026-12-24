<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxScenario;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxRuleResolver;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use Nowo\InvoiceKitBundle\Domain\Value\TaxRateOption;

/**
 * The block B tax choices of one pricing (FR-023 – FR-025): a forced scenario (a rectifying invoice keeps its
 * original's), the intra-EU reverse charge (a valid VIES answer, or a failed one confirmed), the withholding rate (only
 * offered to a Spanish issuer and a Spanish business customer) and the recargo de equivalencia rates by VAT rate
 * (when the customer is in the regime and the issuer country has a catalogue). A full rectifying invoice keeps the
 * recargo rates of its lines (the original's, frozen at its issue, negated): it negates the original exactly whatever
 * the catalogue says today ({@see self::$keepSurcharges}). Stateless.
 *
 * @internal
 */
final readonly class TaxOptions
{
    /**
     * @param array<int, int> $surcharges VAT rate (e4) => recargo rate (e4); empty: no recargo
     */
    public function __construct(
        public ?TaxScenario $scenario = null,
        public bool $reverseCharge = false,
        public ?Percent $withholding = null,
        public array $surcharges = [],
        public bool $keepSurcharges = false,
    ) {
    }

    /**
     * The date of the rate catalogue that prices an invoice: a rectifying invoice is priced and checked under the
     * catalogue of its original's issue date (the rates that original was issued with), any other on `$today`.
     */
    public static function catalogueDate(Invoice $invoice, DateImmutable $today): DateImmutable
    {
        return $invoice->getDocumentType() === DocumentType::Rectifying ? $invoice->getRectifiedIssueDate() ?? $today : $today;
    }

    /**
     * The choices of an invoice for an issuer, its rate catalogue, and the customer to price for (null: the invoice's
     * snapshot; the issue passes the snapshot re-read through the customer port). `$reverseCharge` null: the invoice's
     * stored VIES answer decides.
     *
     * @param list<TaxRateOption> $catalogue
     */
    public static function of(Invoice $invoice, ?IssuerProfile $issuer, array $catalogue, ?CustomerSnapshot $customer = null, ?bool $reverseCharge = null): self
    {
        $customer ??= $invoice->getCustomer();
        $business = ($customer->kind ?? CustomerKind::Business) === CustomerKind::Business;
        $rate     = $invoice->getWithholdingChoiceE4() ?? $issuer?->defaultWithholding?->e4;
        $held     = $rate !== null && TaxRuleResolver::offersWithholding($issuer?->country(), $customer?->address, $business) ? new Percent($rate) : null;
        // The regime is for retail businesses: a choice of "yes" counts for a business customer only (none without a
        // customer, as Invoice::appliesRecargo()).
        $choice  = $invoice->getRecargoOverride();
        $recargo = ($choice === true && (!$business || !$customer instanceof CustomerSnapshot) ? null : $choice) ?? $customer->equivalenceSurcharge ?? false;
        $map     = [];
        if ($recargo) {
            foreach ($catalogue as $option) {
                if ($option->category === TaxCategory::Standard && $option->surchargeRateE4 > 0) {
                    $map[$option->rateE4] = $option->surchargeRateE4;
                }
            }
        }

        $rectifying = $invoice->getDocumentType() === DocumentType::Rectifying;

        return new self($rectifying ? $invoice->getTaxScenario() : null, $reverseCharge ?? $invoice->appliesReverseCharge(), $held, $map, $rectifying && $invoice->getRectificationKind() === RectificationKind::Full);
    }
}
