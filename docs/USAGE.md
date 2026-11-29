# Usage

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
