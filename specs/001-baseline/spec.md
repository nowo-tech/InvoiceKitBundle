# Feature Specification: InvoiceKitBundle baseline

**Feature branch**: `001-baseline`  
**Created**: 2026-11-29  
**Status**: Implemented (0.1.0, block A)  
**Input**: Beacon spec 268 and the accepted contract [`docs/CONTRACT.md`](../../docs/CONTRACT.md) (owner decisions
D-20261129-22/23/24, Q-IK-1 … Q-IK-24 as recommended)  
**Code inventory**: [`code-inventory.md`](code-inventory.md)

## Table of contents

- [Summary](#summary)
- [User Scenarios](#user-scenarios)
- [Requirements](#requirements)
- [Success Criteria](#success-criteria)
- [Explicit non-goals](#explicit-non-goals)
- [Validation](#validation)
- [Version roadmap (informative)](#version-roadmap-informative)

## Summary

A tenant-aware invoicing core for Symfony. The issuer is a tenant of the host; customers are host records or typed on
the draft and copied onto the invoice when it is issued. The bundle owns drafts, issued invoices, totals, tax rules,
numbering counters, stored PDFs and deliveries. The host owns tenants, people, permissions, the series catalogue, the
brand, customers, sources (quotes, deals), exchange rates and the mail transport, each behind a port with a safe
default. Everything is off until `enabled: true` and the feature gate opens for the tenant.

## User Scenarios

### US-01 — Issuer profile (P1)

An organization admin fills the issuer (legal name, tax id, address, IBAN) on the settings page or through the host's
issuer port. **Acceptance**: the IBAN is sealed at rest (secret box bound to tenant + purpose) and only its last four
digits are shown; issuing with an incomplete issuer answers 422 `INV_003` with the missing fields; a stale settings
version answers 409 `INV_012`.

### US-02 — Drafts (P1)

A biller creates a blank draft or one from a host source (quote, deal), edits lines and sees totals and a DRAFT preview
PDF. **Acceptance**: every write is one unit with an optimistic version (409 `INV_001` when stale); line problems are
keyed `lines.<n>.<field>` (422 `INPUT_001`); the source ledger shows how much of a source is already invoiced.

### US-03 — Issue with gapless numbering (P1)

A biller issues a draft. **Acceptance**: the number is drawn from a kit-owned counter per (tenant, type, series,
period) under the sequence row lock, together with the issuer / customer snapshots and totals, in one unit; numbers
are unique per tenant; an issue date earlier than the last issued one of the series answers 409 `INV_013`; issued
invoices are immutable (domain guard, flush guard).

### US-04 — Stored PDF (P1)

**Acceptance**: after the issue commit the PDF is rendered and stored in a second unit (`pending` → `stored`, failures
`failed` and retried by `nowo:invoice-kit:documents:render`); the download re-checks the SHA-256 hash; the PDF answers
409 `INV_011` with Retry-After while it is not stored.

### US-05 — Send (P1)

**Acceptance**: sending waits for the stored PDF, goes through the host's mail sender (Symfony Mailer adapter by
default, 503 `INV_009` when none), records a delivery row (recipients, actor, mail reference) and the `invoice.sent`
audit entry; 1 to 10 recipients.

### US-06 — Lists and totals by series (P2)

**Acceptance**: the list filters by type, lifecycle, delivery, payment, overdue, customer, series keys (≤ 50,
historic keys allowed), dates, currency, source and text, sorted server-side and paginated; `totals()` groups by
series with per-currency sums (D-20261129-24).

### US-07 — API and agent operations (P2)

**Acceptance**: operations `invoice_*` and JSON routes under `<prefix>/invoicing/v1` are off by default; every call
needs a grant with the `amounts` tick, issue / send also `fiscal`, delete `destructive`; POST needs
`Idempotency-Key`, writes on an invoice need `If-Match`; JSON writes need `application/json` (415 otherwise).

### US-08 — GDPR (P2)

**Acceptance**: `export()` lists a subject's invoices and deliveries by customer reference, e-mails or tax ids;
`onErasure()` deletes their drafts, forgets the customer reference on issued invoices (snapshots kept, legal
obligation) and redacts their e-mails from delivery recipients; actor export / erasure replace host people's ids with a
pseudonym.

## Requirements

### Bundle and configuration

- **FR-001** Off by default: with `enabled: false` no services, routes or mapping; with the feature gate closed every
  route and operation answers 404.
- **FR-CFG-001** Strict configuration tree `nowo_invoice_kit` (contract §17), published as container parameters
  without the secret keys; both entity-manager modes (private manager, or `entity_manager: null`).

### Domain

- **FR-002** Issuer profile and kit issuer storage (US-01).
- **FR-003** Tax id validation (ES NIF / NIE / CIF checksums, EU VAT formats).
- **FR-004** Series from the host's catalogue port, kit-owned counters, number formats with `{SERIES}`, `{YYYY}`,
  `{NUM:n}`; `NumberFormat::overlaps()` for host catalogues.
- **FR-005 / FR-006** Drafts and draft lines, blank or from a source (US-02); source ledger.
- **FR-007** Integer minor units per currency exponent; VAT per rate group; half away from zero.
- **FR-008** Issue in two units (Q-IK-3) (US-03, US-04).
- **FR-010** Rate catalogue port (ES 21 / 10 / 4 / 0 % bundled) and the rate rules of lines.
- **FR-011** PDF render (ReportKit bridge) and insert-only document store with hash.
- **FR-012** Send (US-05).
- **FR-013** Lists, invoice page, totals by series (US-06).

### Access, audit, GDPR

- **FR-014** Every call resolves tenant → gate → actor → permissions (`view`, `issue`, `manage`, `amounts_view`);
  denial answers `deny_status` (404 by default). Reads and writes of invoices need `amounts_view`; the settings need
  `manage` alone (0.3.0, Beacon request 2026-11-30: the settings surface carries no amount).
- **FR-015** Audit entries for draft created / updated / deleted, issued, sent, settings changes.
- **FR-016** GDPR export / erasure and the retention setting (US-08).

### Runtime

- **FR-RT-001** FrankenPHP worker mode with the kernel not reset: stateless services, the kit's entity manager cleared
  after every unit and recreated when closed ([`FRANKENPHP-WORKER-AUDIT.md`](../../docs/FRANKENPHP-WORKER-AUDIT.md)).
- **FR-RT-002** Concurrency: one transaction per write unit, row locks in a fixed order, unique keys behind the
  counters, idempotency records ([`CONCURRENCY.md`](../../docs/CONCURRENCY.md)).

## Success Criteria

- **SC-001** 100 % PHP line coverage (`composer test-coverage-100`), PHPStan level max, Deptrac clean.
- **SC-002** The Database suite passes on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 in two time zones.
- **SC-003** No number gap or duplicate under concurrent issues (two-connection tests).
- **SC-004** The demo e2e (issuer → draft → issue → PDF → send) passes on `demo/symfony8`.

## Explicit non-goals

- Rectifying invoices, pro-formas, VIES, reverse charge, IRPF withholding, recargo de equivalencia (block B).
- VeriFactu (block C, through `InvoiceIssueParticipantInterface`), payments (block D), exports (block E).
- MailKit, CRM and SearchKit bridges and the retention redaction command (0.1.x / 0.2; the ports are in place).
- Owning customers, tenants, people, permissions or the series catalogue.

## Validation

```bash
make test-coverage-100
make test-with-db
make release-check
```

## Version roadmap (informative)

| Version | Scope |
| --- | --- |
| 0.1.0 | Block A: issuer, series, drafts, issue, PDF, send |
| 0.1.x / 0.2 | MailKit, CRM and SearchKit bridges; retention redaction command |
| 0.3.0 | Settings on `manage` alone; the deprecated `@NowoInvoiceKit` Twig alias removed |
| later | Blocks B – E; 1.0.0 after E with a full REQ audit |
