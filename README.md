# InvoiceKitBundle

Tenant-aware invoicing for Symfony: an issuer and numbering series per tenant, drafts, **gapless numbers drawn at
issue**, **immutable issued invoices**, VAT per rate group in integer minor units, a branded PDF stored with its
SHA-256, sending through the host, a JSON API and agent-ready operations. Off by default, on a private entity manager,
with a UiKit + FormKit UI in 7 locales.

**Status:** 0.1.0 (block A: issuer, series, drafts, issue, PDF, send) is being prepared. Rectifying invoices and
pro-formas (B), VeriFactu (C), payments (D) and exports (E) follow.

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

## Development

`make up`, `make test`, `make test-coverage-100`, `make phpstan`, `make cs-check`, `make deptrac`, `make release-check`.

## License

MIT — see [LICENSE](LICENSE).
