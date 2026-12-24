# Security model

How InvoiceKit protects invoices, money and personal data. Reporting a vulnerability: see
[`.github/SECURITY.md`](../.github/SECURITY.md).

## Table of contents

- [Access](#access)
- [Integrity of issued invoices](#integrity-of-issued-invoices)
- [Secrets](#secrets)
- [Inputs and outputs](#inputs-and-outputs)
- [Abuse limits](#abuse-limits)
- [API](#api)
- [Audit and privacy](#audit-and-privacy)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)

## Access

- Off by default (`enabled`, then the tenant's feature gate). Every service resolves tenant → gate → actor →
  permissions on every call; nothing is cached across requests (FrankenPHP worker mode).
- Deny by default: `view` and `issue` each need `amounts_view` too (an invoice is all amounts). Since 0.3.0 the
  settings need `manage` alone: they show and return no amount (issuer, masked IBAN, payment-terms days, retention,
  mail texts), which a test asserts with a checker that refuses `amounts_view`. A host that wants the settings only
  for finance staff maps `manage` to such staff. A missing
  permission answers `security.deny_status` (404 by default), so the existence of an invoice is never revealed.
- Tenant isolation: every query names the tenant; every row read back is re-checked byte for byte (`===`); id, key,
  number and hash columns use a binary NO PAD collation on MySQL / MariaDB.
- `security.allow_unauthenticated` is for demos only and fails the container build in `prod`.

- `manage` controls where customers pay and what they read: the issuer IBAN (and BIC, account holder) printed on
  every new invoice, and the mail texts, default notes and legal footer sent or printed with it. A person with `manage`
  can therefore redirect payments, so map `manage` only to trusted staff. Hosts should alert on the audit entry
  `invoice.issuer.changed` when its `fields` contain `iban` (the audit lists field names only, never the value).
- `InvoiceSettingsService::get()` never returns the full issuer IBAN: the view carries the masked one only.
- Block B writes (rectify, convert, withdraw) need `issue` + `amounts_view` like any other invoice write, and answer 404
  for another tenant's or a missing invoice. Confirming the reverse charge despite a failed VIES answer is a fiscal
  decision of the person: it is stored on the invoice (`vies_overridden`) and audited `invoice.vies_overridden` with the
  status and the actor; hosts should review those entries.

## Integrity of issued invoices

- Gapless numbers: drawn under the sequence row lock inside the issue unit; unique keys on `(tenant, number)` and
  `(tenant, type, series, period, value)`; a chronology guard per counter scope.
- Rectifying invoices never change their original's fiscal columns: the persistence guard lets an issued invoice move
  only along the block B lifecycle moves (rectified partially, voided, converted, withdrawn) with its rectified and
  outstanding amounts. The cumulative limit is checked under the original's row lock, so two rectifying invoices issued
  at the same time cannot exceed the original; a rectifying invoice cannot itself be rectified.
- Immutability in three layers: domain mutators, the `onFlush` persistence guard on the kit's entity manager, and the
  SHA-256 of the stored PDF re-checked on every download and before every send (a mismatch is never served, it is
  logged critically and audited `invoice.document_tampered`).

## Secrets

- The issuer IBAN is sealed at rest (XChaCha20-Poly1305 with `secrets.keys`, or DoctrineEncrypt), bound to the tenant and
  the purpose, so a sealed value copied to another tenant or column does not open. Keys are never container parameters
  and never logged. Lists and logs only show the masked IBAN.
- The issue snapshot seals the IBAN again under its own purpose; it is opened only to render the PDF.

## Inputs and outputs

- Every value object validates its input (UTF-8, lengths, control characters, ISO codes, IBAN mod-97, tax id
  checksums). Money is integers in minor units; the tax engine refuses overflows instead of wrapping.
- Logos: PNG or JPEG `data:` URIs checked by their magic bytes, at most 512 KiB; SVG is refused (scripts and external
  references cannot be sanitised safely for the PDF renderer). The renderer loads nothing remote.
- Texts typed by users (descriptions, notes, names) are escaped in pages and PDFs; e-mail subjects are one line.
- PDFs are served with `Content-Disposition: attachment` and a sanitised file name, `Cache-Control: no-store` and
  `X-Content-Type-Options: nosniff`.

## Abuse limits

Rate limits per tenant and actor (per token on the API): send, preview (each runs the PDF renderer), issue, PDF
download and API calls answer 429 + `Retry-After` (`rate_limits.*`).

## API

Off by default. CSRF: JSON writes need `application/json` plus `Idempotency-Key` (POST) or `If-Match`; a cross-site form
can send none of them. The grant of a token (level and the `amounts`, `destructive`, `fiscal` ticks) is enforced as
given; hosts cap what a token may carry. Agent tools cannot issue or send unless `api.mcp.allow_fiscal` and the token's
fiscal tick. Errors carry static messages without ids, names or amounts.

## Audit and privacy

Audit entries carry ids, numbers, codes, counts and field names only: never line texts, amounts, IBANs, VAT numbers
or customer data (`invoice.rectified` carries ids, numbers, kind and cause; `invoice.vies_overridden` the VIES status).
The VAT number reaches the host's VIES adapter only, never a log of the kit. GDPR: issued invoices are kept for the legal retention period (art. 17.3.b); erasure deletes drafts, forgets the
customer reference and redacts delivery recipients; actor ids can be pseudonymised. The retention redaction command
ships in a later release (no 0.1.0 invoice reaches the end of its retention before then).

## Release security checklist (12.4.1)

Before each 0.x tag and 1.0.0 (REQ-SEC-004):

1. An independent AI security audit of the phase is recorded with a passing grade; every blocking finding is fixed and
   checked again. Permissions, GDPR erasure, the issue unit and the stored-PDF integrity check (data-loss and
   tampering paths) are audited before the tag.
2. Permission tests cover every route x profile (no tenant, feature off, no actor, view, issue, manage, another
   tenant's id) with the expected 404 / 403 / 200 / 303 (contract).
3. The GDPR tests pass: erasure deletes drafts, forgets the customer reference and redacts delivery recipients, and
   issued invoices stay for the legal retention period.
4. Collation tests on MySQL 8.4 and MariaDB 11.4 show that `bob` vs `Bob`, `bob ` and NBSP / ZWSP look-alikes never
   match for tenant, number and key columns.
5. Igor and the phpstan-frankenphp rules pass; the worker-mode test is green.
