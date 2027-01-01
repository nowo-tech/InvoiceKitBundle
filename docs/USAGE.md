# Usage

## Table of contents

- [Services](#services)
- [Sources](#sources)
- [Filters of the invoice list](#filters-of-the-invoice-list)
- [Totals by series](#totals-by-series)
- [Retry documents](#retry-documents)
- [Override templates](#override-templates)
- [Override translations](#override-translations)

## Services

Inject the interfaces (all public):

```php
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\DeliveryServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;

$id = $drafts->createBlank(new DraftInput(
    customer: new CustomerSnapshot('Buyer SL', new PostalAddress('ES', 'Calle 1', null, '28001', 'Madrid'), new TaxId('B12345674', 'ES'), 'buyer@example.com'),
    lines: [new DraftLineInput('Consulting', 10_000 /* 1.0000 */, 10_000 /* 100.00 EUR */, 210_000 /* 21 % */)],
));
$outcome = $issuer->issue($id, $expectedVersion);        // number F2026-00001, PDF stored
$delivery->send($id, new SendInput(['buyer@example.com']));
```

Quantities and rates are integers in ten-thousandths (`e4`); amounts are integers in the currency's minor units.

Block B (0.4.0):

```php
use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Application\Input\RectificationInput;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;

// A rectifying invoice by differences (a 20.00 discount at 21 %), issued like any draft: 422 INV_014 over the limit.
$draft = $rectification->createDraft(new InvoiceId($id), new RectificationInput(
    RectificationKind::Differences, RectificationCause::R1, null,
    [new DraftLineInput('Agreed discount', 10_000, -2_000, 210_000)],
));
$issuer->issue($draft->id, $draft->version);
// Full: the original's lines negated, the original becomes voided.
$rectification->createDraft(new InvoiceId($id), new RectificationInput(RectificationKind::Full, RectificationCause::R4));

// A pro-forma, then the invoice draft made from it (or withdraw it).
$proforma = $drafts->createBlank(new DraftInput(customer: $customer, lines: $lines, type: DocumentType::Proforma));
$issuer->issue($proforma, $version);
$invoiceDraft = $proformas->convertToInvoice(new InvoiceId($proforma));

// IRPF 15 % on the lines marked subject to it; recargo de equivalencia on.
$drafts->update($id, new DraftInput(withholdingRate: new Percent(150_000), recargo: true), $version);
// Reverse charge although VIES did not validate the VAT number (audited invoice.vies_overridden).
$issuer->issue($id, $version, new IssueOptions(confirmViesFailure: true));
```

`$rectification` is `RectificationServiceInterface`, `$proformas` `ProformaServiceInterface`. The issue outcome's
`warnings` may carry `vies_invalid` / `vies_unavailable` (domestic VAT applied) and `over_invoicing`.

## Sources

Implement `InvoiceSourceProviderInterface` (autoconfigured) to let users create drafts from your documents:

```php
final readonly class QuoteSource implements InvoiceSourceProviderInterface
{
    public function type(): string { return 'crm.quote'; }

    public function document(TenantRef $tenant, SourceRef $source): ?SourceDocument
    {
        // Return null when the quote is missing, hidden for the current user, or not accepted.
    }
}
```

Then `$drafts->createFromSource(SourceRef::parse('crm.quote:…'))`, or the page `/invoices/new?source=crm.quote:…`.
`InvoiceReaderInterface::sourceLedger()` gives the invoiced total and the remainder for your source page.

## Filters of the invoice list

`/invoices` takes its filters from the URL, so a link or a bookmark opens a filtered list:

| Parameter | Value |
| --- | --- |
| `q` | text in the number or the customer name, at most 100 characters |
| `type`, `lifecycle`, `delivery`, `payment` | one value of the enum (`invoice`, `issued`, `not_sent`, `unpaid`, …) |
| `from`, `to` | issue dates, exactly `YYYY-MM-DD` |
| `series_key[]` | one or more keys of series with documents of any type, archived ones included, at most 50 |
| `currency` | three letters (`EUR`, or `eur`) |
| `sort`, `direction`, `per_page`, `page` | order, `asc` / `desc`, 10 / 25 / 50 / 100, page |

An empty parameter is no filter. A filter that cannot be read shows its error and no rows, never a wider list; when
several cannot be read, each shows its own. An unknown `sort`, `direction` or `per_page` shows its error, and the list and
the field keep the default (`created_at`, `desc`, 25).

A series key that several document types share is one choice, with the label of the first type that uses it (invoice,
rectifying invoice, pro-forma), and finds the documents of all of them; add `type` to narrow it.

The page shows the main filters and folds delivery, series, currency, sort and order under "More filters", which says how
many of delivery, series and currency are set and opens when there is one. Sort and order filter nothing, so they neither
count nor open it. Labels stand above the fields, or inside them if your
application asks UiKit for it:

```yaml
nowo_ui_kit:
    theme:
        pages:
            list: { filters: { names: inside } }   # default: above
```

## Totals by series

`InvoiceTotalsBySeriesInterface::totals(new InvoiceFilter(seriesKeys: ['default'], from: …, to: …))` returns, per
series, the count and the totals per currency of the issued documents.

## Retry documents

Schedule `bin/console nowo:invoice-kit:documents:render` every few minutes (failed renders, stale pending ones), and
`nowo:invoice-kit:api:purge-idempotency` daily when the API is on.

## Override templates

The pages and the PDF are Twig templates in the `@NowoInvoiceKitBundle` namespace (REQ-TWIG-001). Override one by copying it
to the same path under `templates/bundles/NowoInvoiceKitBundle/` in your application:

| Template | Used by |
| --- | --- |
| `invoice/show.html.twig` | the invoice page |
| `form.html.twig` | the draft editor, issue, send and filter forms |
| `settings.html.twig` | the settings page (issuer, retention, e-mail template) |
| `pdf/invoice.html.twig` | the PDF rendered by the ReportKit bridge (`ReportKitInvoiceRenderer::TEMPLATE`) |

The pages extend the UiKit page scaffolds; keep the blocks you do not change. A PDF override changes only documents
rendered after it; stored PDFs keep their bytes and hash.

## Override translations

Strings use the `NowoInvoiceKitBundle` domain in en, es, it, fr, pt, de and nl (REQ-I18N-001). Override a key in your
application's `translations/NowoInvoiceKitBundle.<locale>.yaml`; application translations win over the bundle's.
