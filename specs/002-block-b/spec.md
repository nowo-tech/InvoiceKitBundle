# Feature Specification: InvoiceKitBundle block B (rectifying invoices, pro-formas, VIES, withholding, recargo)

**Feature branch**: `feat/block-b`  
**Created**: 2026-12-24  
**Status**: Implemented (0.4.0, block B), not released  
**Input**: Beacon request `docs/ops/BUNDLES-REQUESTS/2026-12-24-invoicekit-blocks-b-d-e.md` (block B), block C request
`2026-12-01-invoicekit-verifactu-block-c.md` (request 2, D-20261201-13 C7), Beacon spec 268; owner decisions 2026-12-24
(a rectifying invoice is not rectifiable in v1; no overpayment or customer credit; gateway keys on the host)  
**Tasks**: [`tasks.md`](tasks.md)

## Table of contents

- [Summary](#summary)
- [User Scenarios](#user-scenarios)
- [Requirements](#requirements)
- [Success Criteria](#success-criteria)
- [Explicit non-goals](#explicit-non-goals)
- [Open questions](#open-questions)

## Summary

Block B completes the document types of block A: rectifying invoices (by differences or full, causes R1 – R4, a
cumulative limit per original checked under its row lock), pro-formas (no fiscal value, converted into an invoice draft
or withdrawn), the VIES port deciding the intra-EU B2B reverse charge, the IRPF withholding and the recargo de
equivalencia. The issue participant (block C) receives what VeriFactu needs to chain R1 – R4 records.

## User Scenarios

### US-B1 — Rectifying invoice (P1)

A biller rectifies an issued invoice: by differences (corrective lines, negative prices) or full (the original's lines
negated), with a cause. **Acceptance**: the draft keeps the original's customer, currency, rate and tax treatment; the
issue locks the original, re-reads it and refuses when the rectifying invoices would exceed it (422 `INV_014`, no number
drawn); the original becomes partially rectified or voided and its outstanding follows; a rectifying invoice or a
pro-forma cannot be rectified (422 `INV_015`); audit `invoice.rectified` (ids, numbers, kind, cause, no amount), event
`InvoiceRectified`; the participant receives kind `I`, the cause and the rectified invoice's number and date; the PDF
names the rectified invoice and the cause.

### US-B2 — Pro-forma (P2)

A biller sends a pro-forma, later converted into an invoice. **Acceptance**: own series; issued without the issue
participant; outstanding 0, never in the customer amounts; "no fiscal value" legend on the page and the PDF;
`convertToInvoice()` makes an invoice draft linked both ways and moves the pro-forma to converted (once);
`withdraw()` moves it to withdrawn.

### US-B3 — VIES and reverse charge (P1)

A biller invoices a business in another EU member state. **Acceptance**: the VIES port is asked outside the units;
valid ⇒ reverse charge (goods E5, services N2, legal mention per supply kind); failed ⇒ domestic VAT with a warning, or
the reverse charge when the person confirms at the issue (stored, audited `invoice.vies_overridden` with the status,
never the VAT number); an answer that changed since the draft answers 422 `INV_016`.

### US-B4 — Withholding and recargo (P2)

A Spanish professional withholds IRPF; a retailer customer pays the recargo de equivalencia. **Acceptance**: the
withholding rate (draft, else the issuer's default) applies to the lines marked subject to it, for a Spanish business
customer only; the recargo (the draft's choice, else the customer's flag) uses the catalogue rate of each VAT rate; the
page and the PDF show the withholding line with its rate and the recargo column.

## Requirements

- **FR-020** Rectifying drafts from an issued invoice (`RectificationServiceInterface`), kinds `differences` / `full`,
  causes `R1` – `R4`, rectifying series; edits keep the original's customer, currency, rate and tax choices.
- **FR-021** Rectifying issue: lock order draft → original → sequence row; original re-read under its lock; cumulative
  limit on `rectified_total_minor`; lifecycle `rectified_partially` / `voided`; outstanding = total − rectified − paid.
- **FR-022** Pro-formas: create, issue (no participant), convert (insert first, then lock and re-check), withdraw.
- **FR-023** VIES port (`tax.vies_checker`), reverse charge, confirmation and its audit, `INV_016`.
- **FR-024** IRPF withholding and recargo de equivalencia on drafts, issue, page and PDF.
- **FR-025** `IssuedInvoiceRecord`: `rectificationKind` (`I` / `S` / null), `rectificationCause`, `rectifiedInvoices`.
- Kit rules: tenant → gate → actor → permissions on every call (404); `Money` / minor units; no foreign key to host
  tables; worker-safe; XML mapping; DDL per platform in UPGRADING; the issued-invoice guard allows only the block B
  lifecycle moves.

## Success Criteria

- Two rectifying invoices of one original issued at the same time by different people never exceed it
  (`RectificationRaceTest`: interleaved on every engine; held lock on MySQL, MariaDB, PostgreSQL).
- 100 % coverage, PHPStan, deptrac, Igor, PHPDoc and translation checks green; the Database suite on SQLite, MySQL 8.4,
  MariaDB 11.4 and PostgreSQL 16.

## Explicit non-goals

- Rectifying a rectifying invoice; substitution (`S`) rectifying invoices; customer credit / overpayment (block D).
- API operations for block B (a later minor).
- A VIES client in the kit (the host's adapter holds the gateway and its keys).

## Open questions

See the Q-IK4-n list in the hand-over (kind `I` for full, API scope, extra pro-forma audits, negative unit prices on
invoices, full rectification after a partial one, refused rate changes on rectifying drafts).
