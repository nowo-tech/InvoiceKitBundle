<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceLine;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocument;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocumentGroup;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocumentLine;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxGroupTotal;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxRuleResolver;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\Decimal;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;

use function explode;
use function trim;

/**
 * Builds the renderer's input from an invoice (contract §13): amounts formatted with the currency's exponent, rates and
 * quantities as decimals, the legal mentions one per line. A draft preview has no number. Stateless.
 *
 * @internal
 */
final class DocumentBuilder
{
    /**
     * The document of an invoice.
     *
     * @param list<InvoiceLine> $lines
     * @param list<TaxGroupTotal> $groups
     * @param list<string> $mentions translated mentions (a draft's are computed; an issued invoice's are frozen)
     */
    public static function build(Invoice $invoice, array $lines, array $groups, IssuerProfile $issuer, ?CustomerSnapshot $customer, string $locale, array $mentions): InvoiceDocument
    {
        $e        = $invoice->getCurrencyExponent();
        $money    = static fn (int $minor): string => Money::format($minor, $e);
        $rows     = [];
        $scenario = $invoice->getTaxScenario();
        // A draft's and a pro-forma's lines are stored as typed (a pro-forma is never frozen: no fiscal value).
        $draft = $invoice->getLifecycle() === Lifecycle::Draft || $invoice->getDocumentType() === DocumentType::Proforma;
        foreach ($lines as $line) {
            // A draft's lines are stored as typed (the scenario's rules give the printed tax); an issued invoice's as
            // the issue froze them.
            $applied  = $draft ? TaxRuleResolver::apply($scenario, $line->toInput()) : $line->toInput();
            $discount = match (true) {
                $line->getDiscountPercentE4() !== null => Decimal::format($line->getDiscountPercentE4(), 4) . ' %',
                $line->getDiscountMinor() !== null     => $money($line->getDiscountMinor()),
                default                                => null,
            };
            $rows[] = new InvoiceDocumentLine($line->getDescription(), $line->getSku(), Decimal::format($line->getQuantityE4(), 4), $money($line->getUnitPriceMinor()), $discount, $money($line->getBaseMinor()), Decimal::format($applied->taxRateE4, 4), $applied->category->value, $applied->exemptionCode?->value);
        }
        $printed = [];
        foreach ($groups as $group) {
            $printed[] = new InvoiceDocumentGroup($group->category->value, Decimal::format($group->taxRateE4, 4), $group->exemptionCode?->value, $money($group->baseMinor), $money($group->taxMinor), $money($group->surchargeMinor), $group->taxEurMinor === null ? null : Money::format($group->taxEurMinor, 2), $group->surchargeRateE4 === 0 ? null : Decimal::format($group->surchargeRateE4, 4));
        }
        $rate = $invoice->getRate();

        return new InvoiceDocument(
            $invoice->getId(),
            $invoice->getDocumentType(),
            $invoice->getNumber(),
            $invoice->getSeriesLabel(),
            $invoice->getIssueDate()?->value,
            $invoice->getOperationDate()?->value,
            $invoice->getDueDate()?->value,
            $invoice->getCurrency(),
            $locale,
            $issuer,
            $customer ?? new CustomerSnapshot('—', new PostalAddress($issuer->country() ?? 'ES')),
            $rows,
            $printed,
            $money($invoice->getNetMinor()),
            $money($invoice->getTaxMinor()),
            $money($invoice->getSurchargeMinor()),
            $invoice->getWithholdingMinor() !== 0 ? $money($invoice->getWithholdingMinor()) : null,
            $money($invoice->getTotalMinor()),
            $rate?->decimal(),
            $invoice->getTaxEurMinor() === null ? null : Money::format($invoice->getTaxEurMinor(), 2),
            $invoice->getTotalEurMinor() === null ? null : Money::format($invoice->getTotalEurMinor(), 2),
            $invoice->getPaymentTerms(),
            $invoice->getCustomerNotes(),
            $mentions,
            $issuer->legalFooter,
            $invoice->getRectifiedNumber(),
            $invoice->getRectifiedIssueDate()?->value,
            $invoice->getRectificationCause()?->value,
            $invoice->getRectificationKind()?->value,
            $invoice->getWithholdingMinor() !== 0 && $invoice->getWithholdingRateE4() !== null ? Decimal::format($invoice->getWithholdingRateE4(), 4) : null,
        );
    }

    /**
     * The frozen mentions of an issued invoice as a list.
     *
     * @return list<string>
     */
    public static function mentionsOf(?string $frozen): array
    {
        $out = [];
        foreach (explode("\n", $frozen ?? '') as $line) {
            if (trim($line) !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }
}
