# InvoiceKitBundle

[![CI](https://github.com/nowo-tech/InvoiceKitBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/InvoiceKitBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/invoice-kit-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/invoice-kit-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/invoice-kit-bundle.svg)](https://packagist.org/packages/nowo-tech/invoice-kit-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/InvoiceKitBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/InvoiceKitBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** [Install from Packagist](https://packagist.org/packages/nowo-tech/invoice-kit-bundle) · Give it a **star** on [GitHub](https://github.com/nowo-tech/InvoiceKitBundle) so more developers can find it.

Tenant-aware invoicing for Symfony: an issuer and numbering series per tenant, drafts, **gapless numbers drawn at
issue**, **immutable issued invoices**, VAT per rate group in integer minor units, a branded PDF stored with its
SHA-256, sending through the host, a JSON API and agent-ready operations. Off by default, on a private entity manager,
with a UiKit + FormKit UI in 7 locales.

**Status:** 0.1.0 (block A: issuer, series, drafts, issue, PDF, send) is being prepared. Rectifying invoices and
pro-formas (B), VeriFactu (C), payments (D) and exports (E) follow.

> 📋 **Compatible with Symfony 7.4 and 8.x** on PHP 8.2 – 8.6.

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**: it is tested with the kernel kept alive and not reset between requests (see [FrankenPHP worker audit](docs/FRANKENPHP-WORKER-AUDIT.md)).

## Table of contents

- [Features](#features)
- [Installation](#installation)
- [Requirements](#requirements)
- [Screenshots](#screenshots)
- [Demo](#demo)
- [Development](#development)
- [Documentation](#documentation)
- [Tests and coverage](#tests-and-coverage)
- [License](#license)
- [Contributing](#contributing)

## Features

- **Issuer per tenant**: kit storage with the IBAN sealed at rest (libsodium or DoctrineEncrypt), or the host's issuer port.
- **Series and gapless numbering**: the host's series catalogue, kit-owned counters per tenant, type, series and period, drawn under a row lock at issue.
- **Drafts**: blank or from a host source (quotes, deals), lines with discounts, a DRAFT preview PDF and a source ledger.
- **Immutable issued invoices**: issuer and customer snapshots, a domain guard, a flush guard and a SHA-256 re-check on download.
- **Tax engine**: integer minor units per currency, VAT per rate group, exempt and export rules, half away from zero.
- **PDF and send**: ReportKit renderer, insert-only document store, sending through the host's mail sender (Symfony Mailer adapter) with a delivery log.
- **UI, API and agents**: UiKit + FormKit pages in 7 locales, a JSON API under `<prefix>/invoicing/v1` with OpenAPI, and `invoice_*` operations for MCP hosts (off by default).
- **Access and GDPR**: tenant → feature gate → actor → permission on every call (404 on denial by default), audit entries, GDPR export and erasure that keep issued invoices.
- **Runtime**: private entity manager or the host's default one, four database engines, FrankenPHP worker mode.

## Installation

```bash
composer require nowo-tech/invoice-kit-bundle
```

Then follow [docs/INSTALLATION.md](docs/INSTALLATION.md) (entity manager, secret key, tables, routes) and
[docs/CONFIGURATION.md](docs/CONFIGURATION.md).

## Requirements

PHP `>=8.2 <8.7` with `ext-sodium`, Symfony `^7.4 || ^8.0`, Doctrine ORM 3, `nowo-tech/transaction-doctrine`,
`nowo-tech/ui-kit-bundle`, `nowo-tech/form-kit-bundle`. Optional: `nowo-tech/report-kit-bundle` (PDF renderer),
`symfony/mailer`, `nowo-tech/doctrine-encrypt-bundle`.

## Screenshots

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

## Demo

`demo/symfony7` (Symfony 7.4, http://localhost:8273) and `demo/symfony8` (Symfony 8.1, http://localhost:8272):
FrankenPHP worker mode, MySQL, UiKit + FormKit, ReportKit PDFs (Dompdf), Symfony Mailer on the null transport, in-memory
users `ana` (reads), `mia` (drafts, issues, sends) and `admin` (also the settings), password `demo`. Run
`make -C demo up-symfony8`, then `make test-e2e` for the Playwright run and `make demo-screenshots` (fresh stack) to
refresh `docs/images/demo/*.webp`; `make demo-smoke` boots each demo and expects HTTP 200. See
[docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md).

## Development

`make up`, `make test`, `make test-coverage-100`, `make phpstan`, `make cs-check`, `make deptrac`, `make release-check`.

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)

### Additional documentation

- [Contract](docs/CONTRACT.md)
- [API](docs/API.md) and [OpenAPI](docs/openapi/invoicing-v1.yaml)
- [Architecture](docs/ARCHITECTURE.md)
- [Concurrency](docs/CONCURRENCY.md)
- [FrankenPHP worker audit](docs/FRANKENPHP-WORKER-AUDIT.md)
- [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md)
- [PSR evaluation](docs/PSR.md)
- [GitHub CI](docs/GITHUB_CI.md)
- [Branching](docs/BRANCHING.md)

## Tests and coverage

- Tests: PHPUnit unit and integration suites (`make test`), the Database suite on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 in two time zones (`make test-with-db`), and Playwright e2e on `demo/symfony8` (`make test-e2e`).
- PHP (Lines): **100%** of `src/` (4118/4118 lines, 708/708 methods, 179/179 classes; 415 tests in the default suite, CI run 2026-12-14); `make test-coverage-100` and the CI Code Coverage job fail below 100% (REQ-TEST-003).
- TS/JS: N/A (no shipped scripts; the Playwright specs test the demo)
- Python: N/A

## License

MIT — see [LICENSE](LICENSE).

## Contributing

See [CONTRIBUTING.md](docs/CONTRIBUTING.md) and [BRANCHING.md](docs/BRANCHING.md).
