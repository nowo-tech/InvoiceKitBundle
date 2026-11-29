# Spec-driven development

## Table of contents

- [Layers](#layers)
- [Public API (Packagist contract)](#public-api-packagist-contract)
- [User stories](#user-stories)
- [Functional scope](#functional-scope)
- [Validation](#validation)
- [Requirement identifiers (`REQ-*`)](#requirement-identifiers-req-)
- [Suggested workflow for contributors](#suggested-workflow-for-contributors)
- [GitHub Spec Kit (summary)](#github-spec-kit-summary)
- [Engram relationship](#engram-relationship)
- [See also](#see-also)

## Layers

This repository uses **spec-driven development** with three layers that stay in sync:

1. **GitHub Spec Kit baseline** — [`specs/001-baseline/`](../specs/001-baseline/) ([`spec.md`](../specs/001-baseline/spec.md), [`code-inventory.md`](../specs/001-baseline/code-inventory.md)). **Operator manual:** [`SPEC-KIT.md`](SPEC-KIT.md).
2. **Product behavior** — the accepted contract [`CONTRACT.md`](CONTRACT.md) (block A: issuer, series, drafts, issue, PDF, send), integrator docs ([`USAGE.md`](USAGE.md), [`CONFIGURATION.md`](CONFIGURATION.md), [`API.md`](API.md)) and [`CONCURRENCY.md`](CONCURRENCY.md).
3. **Traceability anchors** — `REQ-*` in Makefiles and alignment with org-wide checklist docs ([`ENGRAM.md`](ENGRAM.md)).

PHPUnit and PHPStan enforce contracts in CI. There is no separate executable spec language; Spec Kit specs, tests, and static analysis are the mechanical proof alongside this document.

---

## Public API (Packagist contract)

| Artifact | Responsibility |
| -------- | -------------- |
| `Nowo\InvoiceKitBundle\Application\*Interface` | Public services: drafts, issue, delivery, reader, totals by series, settings, personal data (GDPR) |
| `Nowo\InvoiceKitBundle\Domain\Port\*Interface` | Host ports (tenant, feature gate, actor, access, issuer, series, customers, sources, tax ids, rates, brand, renderer, document store, mail, audit, secret box, issue participant, actor directory) |
| `Nowo\InvoiceKitBundle\Domain\Value\*`, `Domain\Enum\*`, `Domain\Read\*` | Value objects, enums and read models of the public signatures |
| `Nowo\InvoiceKitBundle\Domain\Event\*` | Events dispatched after commit (draft created / deleted, issued, document stored, sent) |
| `Nowo\InvoiceKitBundle\Api\InvoiceApiOperationsInterface` | In-process API operations (`invoice_*` tools); JSON routes under `<prefix>/invoicing/v1` |
| Route loaders `nowo_invoice_kit_ui`, `nowo_invoice_kit_settings_ui`, `nowo_invoice_kit_api` | UI pages and the JSON API |
| Console `nowo:invoice-kit:documents:render`, `nowo:invoice-kit:api:purge-idempotency` | Document retries and idempotency cleanup |
| Extension `nowo_invoice_kit` | Configuration tree ([`CONFIGURATION.md`](CONFIGURATION.md)) |
| Tables `<prefix>invoice*` | XML-mapped entities, DDL in [`UPGRADING.md`](UPGRADING.md) |

**Out of package API:** `demo/symfony8`, FrankenPHP demos — illustrative only.

---

## User stories

| ID | Story |
| --- | --- |
| US-01 | **As an** organization admin, **I want** to store the issuer profile (legal name, tax id, address, IBAN sealed at rest) **so that** invoices carry it. |
| US-02 | **As a** biller, **I want** drafts from scratch or from a host source (quote, deal) **so that** I do not retype lines. |
| US-03 | **As a** biller, **I want** to issue a draft with a gapless number per tenant, type, series and period **so that** numbering is legal. |
| US-04 | **As a** biller, **I want** a stored, hashed PDF of every issued invoice **so that** the document cannot change after issue. |
| US-05 | **As a** biller, **I want** to send the issued invoice by e-mail **so that** the customer receives it, with a delivery log. |
| US-06 | **As an** integrator, **I want** host ports with safe defaults and both entity-manager modes **so that** standard and DDD hosts work. |
| US-07 | **As an** integrator, **I want** an API and agent tools off by default with explicit grants **so that** automation is opt-in. |
| US-08 | **As a** data controller, **I want** GDPR export and erasure that keep issued invoices **so that** legal retention is respected. |

Full acceptance criteria: [`spec.md`](../specs/001-baseline/spec.md).

---

## Functional scope

**In scope (0.1.0, block A):** kit issuer storage and settings page, kit-owned counters with the series catalogue from a host port, drafts (blank / from source), the pure tax calculator (domestic VAT, exempt, export), the two-unit issue, PDF render + store with hash re-check, send through Symfony Mailer, UI pages, JSON API and agent operations, access house pattern, GDPR export / erasure.

**Out of scope (later blocks, contract §21–§22):** rectifying invoices, pro-formas, VIES, reverse charge, IRPF and recargo (block B), VeriFactu (block C), payments (block D), exports (block E); MailKit, CRM and SearchKit bridges and the retention redaction command (0.1.x / 0.2).

---

## Validation

```bash
make test-coverage-100
make release-check
```

- Demo: `make -C demo/symfony8 up`, then `make test-e2e` (issuer → draft → issue → PDF → send).
- Inventory: every file under `src/` mapped in [`code-inventory.md`](../specs/001-baseline/code-inventory.md).

---

## Requirement identifiers (`REQ-*`)

| ID | Where | What it marks |
| --- | --- | --- |
| REQ-MAKE-006 | Root `Makefile` | `setup-hooks` installs `.githooks/pre-commit` |
| REQ-MAKE-008 | Root `Makefile` | `update-deps` syncs bundle + demo dependencies |
| REQ-TEST-006 | Root `Makefile` | `test-coverage-100` enforces 100% on `src/` |
| REQ-DEMO-005 | `demo/symfony8/Makefile` | `up` prints `Demo started at: http://localhost:<PORT>` |
| REQ-DEMO-007 | `demo/symfony8/Makefile` | `update-bundle` syncs the mounted bundle code |

---

## Suggested workflow for contributors

1. **Clarify behavior** in an issue or draft PR (update [`spec.md`](../specs/001-baseline/spec.md) when scope changes).
2. **Implement** with tests under `tests/` and PHPStan clean.
3. **Anchor scripts and demos** when dev UX changes (`REQ-*` comments in Makefiles).
4. **Ship integrator docs** when behavior or configuration changes ([`USAGE.md`](USAGE.md), [`CONFIGURATION.md`](CONFIGURATION.md), [`CHANGELOG.md`](CHANGELOG.md)).
5. **Keep Spec Kit artifacts in sync** when `src/` changes — update [`code-inventory.md`](../specs/001-baseline/code-inventory.md); see [`SPEC-KIT.md`](SPEC-KIT.md).

---

## GitHub Spec Kit (summary)

| Artifact | Path |
| --- | --- |
| Operator manual | [`SPEC-KIT.md`](SPEC-KIT.md) |
| Baseline spec | [`specs/001-baseline/spec.md`](../specs/001-baseline/spec.md) |
| Code inventory (100%) | [`specs/001-baseline/code-inventory.md`](../specs/001-baseline/code-inventory.md) |
| Constitution | [`.specify/memory/constitution.md`](../.specify/memory/constitution.md) |
| Cursor Agent skills | [`.cursor/skills/`](../.cursor/skills/) |

---

## Engram relationship

Cross-repo documentation hygiene and MCP setup: [`ENGRAM.md`](ENGRAM.md). This file defines **what the bundle guarantees** and **how it is proven**.

---

## See also

- [`SPEC-KIT.md`](SPEC-KIT.md)
- [`INSTALLATION.md`](INSTALLATION.md)
- [`CONFIGURATION.md`](CONFIGURATION.md)
- [`USAGE.md`](USAGE.md)
- [`CONTRIBUTING.md`](CONTRIBUTING.md)
- [`RELEASE.md`](RELEASE.md)
- [`DEMO-FRANKENPHP.md`](DEMO-FRANKENPHP.md)
