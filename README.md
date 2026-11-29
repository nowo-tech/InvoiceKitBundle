# InvoiceKitBundle

Tenant-aware invoicing for Symfony: an issuer and numbering series per tenant, drafts, **gapless numbers drawn at
issue**, **immutable issued invoices**, VAT per rate group in integer minor units, a branded PDF stored with its
SHA-256, sending through the host, a JSON API and agent-ready operations. Off by default, on a private entity manager,
with a UiKit + FormKit UI in 7 locales.

**Status:** 0.1.0 (block A: issuer, series, drafts, issue, PDF, send) is being prepared. Rectifying invoices and
pro-formas (B), VeriFactu (C), payments (D) and exports (E) follow.

<table>
  <tr>
    <td align="center" width="50%">
      <img src="docs/images/demo/invoice-list.webp" alt="Invoice list with two issued invoices and one draft, filters by status, delivery, series and dates" />
      <br /><sub>Invoices: gapless numbers drawn at issue, drafts without a number</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/images/demo/invoice-issued.webp" alt="An issued invoice with its lines, VAT per rate group, stored PDF and one send" />
      <br /><sub>An issued invoice: VAT per rate group, stored PDF, sends</sub>
    </td>
  </tr>
</table>

## Requirements

PHP `>=8.2 <8.7`, Symfony `^7.4 || ^8.0`, Doctrine ORM 3, `ext-sodium`, `nowo-tech/transaction-doctrine`,
`nowo-tech/ui-kit-bundle`, `nowo-tech/form-kit-bundle`. Optional: `nowo-tech/report-kit-bundle` (PDF renderer),
`symfony/mailer`, `nowo-tech/doctrine-encrypt-bundle`.

## Installation

```bash
composer require nowo-tech/invoice-kit-bundle
```

Then follow [docs/UPGRADING.md](docs/UPGRADING.md) (bundles, entity manager, secret key, tables, routes) and
[docs/CONFIGURATION.md](docs/CONFIGURATION.md).

## Documentation

- [Contract](docs/CONTRACT.md): ports, services, tables, numbering, immutability, tax engine, access, configuration
- [API](docs/API.md) and [OpenAPI](docs/openapi/invoicing-v1.yaml)
- [Usage](docs/USAGE.md), [Configuration](docs/CONFIGURATION.md), [Architecture](docs/ARCHITECTURE.md),
  [Concurrency](docs/CONCURRENCY.md), [Security](docs/SECURITY.md), [Upgrading](docs/UPGRADING.md),
  [Changelog](docs/CHANGELOG.md)

## Demo

`demo/symfony7` (Symfony 7.4, http://localhost:8273) and `demo/symfony8` (Symfony 8.1, http://localhost:8272):
FrankenPHP worker mode, MySQL, UiKit + FormKit, ReportKit PDFs (Dompdf), Symfony Mailer on the null transport, in-memory
users `ana` (reads), `mia` (drafts, issues, sends) and `admin` (also the settings), password `demo`. Run
`make -C demo up-symfony8`, then `make test-e2e` for the Playwright run and `make demo-screenshots` (fresh stack) to
refresh `docs/images/demo/*.webp`; `make demo-smoke` boots each demo and expects HTTP 200. See
[docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md).

## Development

`make up`, `make test`, `make test-coverage-100`, `make phpstan`, `make cs-check`, `make deptrac`, `make release-check`.

## License

MIT — see [LICENSE](LICENSE).
