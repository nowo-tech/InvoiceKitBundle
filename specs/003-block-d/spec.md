# Feature Specification: InvoiceKitBundle block D (payments, reminders, Pay link)

**Feature branch**: `feat/block-d`  
**Created**: 2026-12-24  
**Status**: Implemented (0.5.0, block D), not released  
**Input**: Beacon request `docs/ops/BUNDLES-REQUESTS/2026-12-24-invoicekit-blocks-b-d-e.md` (block D, IK-BLOCKS-BDE),
Beacon spec 268; owner decisions 2026-12-24 (a payment above the outstanding amount is refused, no customer credit in
v1, `refundable` only after a rectifying invoice; per-organisation gateway keys are Beacon's own block, the kit exposes
ports only and stores no gateway secret; a rectifying invoice cannot be rectified)  
**Tasks**: [`tasks.md`](tasks.md)

## Table of contents

- [Summary](#summary)
- [User Scenarios](#user-scenarios)
- [Requirements](#requirements)
- [Success Criteria](#success-criteria)
- [Explicit non-goals](#explicit-non-goals)
- [Open questions](#open-questions)

## Summary

Block D fills the payment columns of block A: payments and refunds recorded by hand or by the host's gateway webhook,
each with an idempotency key and checked under the invoice's row lock; mark as paid; voids of mistaken payments;
reminders before and after the due date sent by a per-tenant console sweep; and the host's online *Pay* link on the
invoice page and in the e-mails.

## User Scenarios

### US-D1 — Record a payment (P1)

A biller records a transfer received for an issued invoice, or a refund. **Acceptance**: the amount is in the invoice's
currency and dated today or earlier; the outstanding amount, paid amount and status move in the same transaction; a
payment above the outstanding amount answers 422 `INV_017` and a refund beyond what was paid 422 `INV_018`, nothing
written; the same request sent twice (a double submit, a retried call) answers the first payment; the key reused with
another request answers 422 `IDEMP_002`; a reference that holds a card number is refused; audit
`invoice.payment_recorded` (ids, method, origin, kind; no amount, reference or card data), events
`InvoicePaymentRecorded` and, when it becomes paid, `InvoicePaid`; a pro-forma, a rectifying invoice or a draft take no
payment (409 `INV_002`).

### US-D2 — Mark as paid, void (P1)

**Acceptance**: mark as paid records one payment of the whole outstanding amount (422 `INV_017` when nothing is
outstanding); a void keeps the row (voided, by whom, when), moves the amounts back, is refused when it would leave less
than nothing paid (`INV_018`) or when already voided (409 `INV_002`); audit `invoice.payment_voided`, event
`InvoicePaymentVoided`.

### US-D3 — Reminders (P2)

A tenant enables reminders. **Acceptance**: off by default; one reminder N days before the due date (0: none), then one
the day after it and every N days, at most M; a late sweep sends the latest step once, never a burst; only invoices that
can be paid with something outstanding, a stored PDF and a due date, not redacted; sent to the recipients of the last
send (none ⇒ skipped) with the stored PDF; each step at most once even with concurrent sweeps; the command prints counts
only and exits 1 when one failed or reminders stay pending past the grace period; "at most M" counts the reminder
before the due date; the due steps are filtered in the query (a tenant with thousands of invoices waiting for their
next interval never starves the ones due).

### US-D4 — Pay link (P3)

The host offers online payment. **Acceptance**: with `payments.link_provider`, the invoice page shows the link and the
e-mails carry it (`{pay_link}`; appended when the template lacks it); a provider failure shows no link; the gateway
webhook records the payment through `recordFromGateway()` and a refund through `refundFromGateway()` (idempotent per
event id in the gateway's own key namespace, also when redelivered on a later day; the event's date; system actor,
method `gateway`); every refusal has a documented host action; the stored PDF never changes.

## Requirements

- **FR-040** Payments: `InvoicePaymentServiceInterface` (record, markPaid, void, list, payLink, recordFromGateway),
  `<p>invoice_payment` (unique `(tenant_id, idempotency_key)`), lock the invoice row and re-read it before recording,
  no shared or locking read before the insert, idempotency per key (replay returns the first result), derived payment
  status, EUR counter-value per payment at the invoice's frozen rate, keys unique per tenant and origin, dates not
  before the issue date, best-effort card detection (no card data audited), the subject's payments in the export.
- **FR-041** Reminders: `ReminderSettings` on `<p>invoice_settings`, `InvoiceReminderServiceInterface`,
  `<p>invoice_reminder` (unique `(tenant_id, invoice_id, step)`), claim → mail → record, the console sweep.
- **FR-042** Pay link: `InvoicePaymentLinkProviderInterface`, page and e-mail tokens, never the PDF.
- Kit rules: tenant → gate → actor → permissions on every call (404); `Money` / minor units; worker-safe; XML mapping;
  DDL per platform in UPGRADING; the guard keeps payments insert-and-void only; UiKit / FormKit forms; 7 locales.

## Success Criteria

- Two people paying at the same time never pay more than is outstanding; one key never records two payments
  (`PaymentRaceTest`: interleaved on every engine; held lock on MySQL, MariaDB, PostgreSQL).
- A reminder step is never mailed twice by concurrent sweeps.
- 100 % coverage, PHPStan, deptrac, Igor, PHPDoc, translation and raw-form checks green; the Database suite on SQLite,
  MySQL 8.4, MariaDB 11.4 and PostgreSQL 16.

## Explicit non-goals

- Customer credit, overpayments, payment allocation across invoices.
- Gateway clients or their keys in the kit (Beacon's own block).
- API / MCP operations for payments (a later minor).
- Printing the Pay link on the stored PDF.

## Open questions

- Q-IK5-1 A failed reminder mail uses up its step (no automatic retry). Recommended: keep (at most once; the next step
  follows).
- Q-IK5-2 Payment references are not redacted by the customer erasure (an accounting record). Recommended: keep; the
  form says not to type personal or card data.
- Q-IK5-3 API / MCP payment operations. Recommended: 0.5.1 (sharing the per-origin key namespace).
- Audit ZPR (PR #31): ZPR-1 … ZPR-11 fixed (tasks T9).
