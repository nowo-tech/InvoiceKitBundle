<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

use Nowo\InvoiceKitBundle\Domain\Read\DeliveryView;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDetail;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceLineView;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceSeriesTotals;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceView;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesCurrencyTotals;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesOption;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesUsage;
use Nowo\InvoiceKitBundle\Domain\Read\SourceLedgerView;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxGroupTotal;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;

use function array_map;

use const DATE_ATOM;

/**
 * The JSON shapes of the API (docs/API.md): amounts in minor units with `currency` and `exponent`, quantities and
 * rates as e4 integers, instants in ATOM, untrusted text as data. Stateless.
 *
 * @internal
 */
final class ApiPresenter
{
    /**
     * An invoice row.
     *
     * @return array<string, mixed>
     */
    public static function row(InvoiceView $v): array
    {
        return [
            'id'            => $v->id,
            'type'          => $v->type->value,
            'lifecycle'     => $v->lifecycle->value,
            'number'        => $v->number,
            'series_key'    => $v->seriesKey,
            'series_label'  => $v->seriesLabel,
            'issue_date'    => $v->issueDate?->value,
            'due_date'      => $v->dueDate?->value,
            'customer_name' => $v->customerName,
            'currency'      => $v->currency,
            'exponent'      => $v->exponent,
            'net'           => $v->netMinor,
            'tax'           => $v->taxMinor,
            'total'         => $v->totalMinor,
            'delivery'      => $v->delivery->value,
            'payment'       => $v->payment->value,
            'pdf'           => $v->pdf->value,
            'outstanding'   => $v->outstandingMinor,
            'overdue'       => $v->overdue,
            'version'       => $v->version,
            'created_at'    => $v->createdAt->format(DATE_ATOM),
        ];
    }

    /**
     * An invoice with its lines, groups and deliveries.
     *
     * @return array<string, mixed>
     */
    public static function detail(InvoiceDetail $d): array
    {
        return self::row($d->invoice) + [
            'customer'            => $d->customer instanceof CustomerSnapshot ? self::customer($d->customer) : null,
            'customer_ref'        => $d->customerRef?->toString(),
            'source'              => $d->source?->toString(),
            'issuer'              => $d->issuer,
            'scenario'            => $d->scenario->value,
            'operation_date'      => $d->operationDate?->value,
            'rate'                => $d->rate instanceof ExchangeRate ? ['per_eur' => $d->rate->decimal(), 'date' => $d->rate->date->value, 'source' => $d->rate->source] : null,
            'surcharge'           => $d->surchargeMinor,
            'withholding_rate_e4' => $d->withholdingRateE4,
            'withholding'         => $d->withholdingMinor,
            'tax_eur'             => $d->taxEurMinor,
            'total_eur'           => $d->totalEurMinor,
            'payment_terms'       => $d->paymentTerms,
            'customer_notes'      => $d->customerNotes,
            'internal_notes'      => $d->internalNotes,
            'mentions'            => $d->mentions,
            'lines'               => array_map(self::line(...), $d->lines),
            'groups'              => array_map(self::group(...), $d->groups),
            'deliveries'          => array_map(self::delivery(...), $d->deliveries),
            'document_hash'       => $d->documentHash,
            'verifactu'           => $d->verifactu->value,
            'locale'              => $d->locale,
        ];
    }

    /**
     * A series of the picker.
     *
     * @return array<string, mixed>
     */
    public static function series(SeriesOption $o): array
    {
        return ['key' => $o->series->key, 'label' => $o->series->label, 'format' => $o->series->format, 'default' => $o->default, 'next_number' => $o->nextNumber];
    }

    /**
     * A series with documents.
     *
     * @return array<string, mixed>
     */
    public static function usage(SeriesUsage $u): array
    {
        return ['key' => $u->seriesKey, 'label' => $u->seriesLabel, 'count' => $u->count, 'active' => $u->active];
    }

    /**
     * The totals of a series.
     *
     * @return array<string, mixed>
     */
    public static function totals(InvoiceSeriesTotals $t): array
    {
        return [
            'series_key'   => $t->seriesKey,
            'series_label' => $t->seriesLabel,
            'count'        => $t->count,
            'per_currency' => array_map(static fn (SeriesCurrencyTotals $c): array => ['currency' => $c->currency, 'count' => $c->count, 'net' => $c->netMinor, 'tax' => $c->taxMinor, 'surcharge' => $c->surchargeMinor, 'withholding' => $c->withholdingMinor, 'total' => $c->totalMinor], $t->perCurrency),
        ];
    }

    /**
     * The ledger of a source.
     *
     * @return array<string, mixed>
     */
    public static function ledger(SourceLedgerView $l): array
    {
        return [
            'source'       => $l->source->toString(),
            'currency'     => $l->currency,
            'source_total' => $l->sourceTotalMinor,
            'issued_total' => $l->issuedTotalMinor,
            'draft_total'  => $l->draftTotalMinor,
            'remaining'    => $l->remainingMinor(),
            'percent'      => $l->percent(),
            'invoices'     => array_map(self::row(...), $l->invoices),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function customer(CustomerSnapshot $c): array
    {
        return [
            'name'           => $c->legalName,
            'tax_id'         => $c->taxId?->value,
            'country'        => $c->address->country,
            'address_line1'  => $c->address->line1,
            'address_line2'  => $c->address->line2,
            'postal_code'    => $c->address->postalCode,
            'city'           => $c->address->city,
            'region'         => $c->address->region,
            'email'          => $c->email,
            'kind'           => $c->kind->value,
            'natural_person' => $c->naturalPerson,
            'locale'         => $c->locale,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(InvoiceLineView $l): array
    {
        return [
            'id'                  => $l->id,
            'position'            => $l->position,
            'description'         => $l->description,
            'quantity_e4'         => $l->quantityE4,
            'unit_price'          => $l->unitPriceMinor,
            'discount_percent_e4' => $l->discountPercentE4,
            'discount'            => $l->discountMinor,
            'base'                => $l->baseMinor,
            'tax_category'        => $l->taxCategory->value,
            'tax_rate_e4'         => $l->taxRateE4,
            'exemption_code'      => $l->exemptionCode?->value,
            'exemption_reason'    => $l->exemptionReason,
            'supply_kind'         => $l->supplyKind->value,
            'product_ref'         => $l->productRef,
            'sku'                 => $l->sku,
            'source_line_ref'     => $l->sourceLineRef,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function group(TaxGroupTotal $g): array
    {
        return [
            'key'               => $g->key,
            'category'          => $g->category->value,
            'qualification'     => $g->qualification(),
            'rate_e4'           => $g->taxRateE4,
            'surcharge_rate_e4' => $g->surchargeRateE4,
            'exemption_code'    => $g->exemptionCode?->value,
            'base'              => $g->baseMinor,
            'tax'               => $g->taxMinor,
            'surcharge'         => $g->surchargeMinor,
            'base_eur'          => $g->baseEurMinor,
            'tax_eur'           => $g->taxEurMinor,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function delivery(DeliveryView $d): array
    {
        return ['kind' => $d->kind, 'sent_at' => $d->sentAt->format(DATE_ATOM), 'recipients' => $d->recipients, 'actor_id' => $d->actorId];
    }
}
