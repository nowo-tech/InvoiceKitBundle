# Usage

## Table of contents

- [Services](#services)
- [Sources](#sources)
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
