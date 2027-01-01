# InvoiceKitBundle contract (0.1.0, block A)

The public contract of `nowo-tech/invoice-kit-bundle`: what a host may rely on, and the rules the bundle keeps. Block
A ships the issuer, the series, drafts, the issue, the stored PDF and sending. Later blocks (B rectifying invoices,
pro-formas and advanced taxes; C VeriFactu per organization; D payments and reminders; E exports) extend it without
breaking it.

## Table of contents

- [1. Scope](#1-scope)
- [2. Package and naming](#2-package-and-naming)
- [3. Layers](#3-layers)
- [4. Value objects and enums](#4-value-objects-and-enums)
- [5. Host ports](#5-host-ports)
- [6. Public services](#6-public-services)
- [7. Tables](#7-tables)
- [8. Status machine](#8-status-machine)
- [9. Numbering and the issue](#9-numbering-and-the-issue)
  - [9b. Rectifying invoices, pro-formas, VIES (block B)](#9b-rectifying-invoices-pro-formas-vies-block-b)
  - [9c. Payments, reminders and the Pay link (block D)](#9c-payments-reminders-and-the-pay-link-block-d)
- [10. Concurrency](#10-concurrency)
- [11. Immutability](#11-immutability)
- [12. Tax engine and rounding](#12-tax-engine-and-rounding)
- [13. PDF and hash](#13-pdf-and-hash)
- [14. Access](#14-access)
- [15. API operations and agent tools](#15-api-operations-and-agent-tools)
  - [15a. Series grouping (D-20261129-24)](#15a-series-grouping-d-20261129-24)
- [16. UI routes](#16-ui-routes)
- [17. Configuration](#17-configuration)
- [18. Events and audit](#18-events-and-audit)
- [19. GDPR and retention](#19-gdpr-and-retention)
- [20. Worker mode and host kinds](#20-worker-mode-and-host-kinds)
- [21. Extension points for later blocks](#21-extension-points-for-later-blocks)
- [22. Differences from the design proposal](#22-differences-from-the-design-proposal)

## 1. Scope

A **tenant-aware invoicing core**: the issuer is a tenant of the host (an organization), customers are records of the
host or typed on the draft, copied onto the invoice when it is issued. The bundle owns drafts, issued invoices, totals,
tax rules, numbering counters, stored PDFs and deliveries. The host owns tenants, people, permissions, the series
catalogue, the brand, the customers, the sources (quotes, deals), exchange rates and the mail transport.

It works without any CRM: a customer typed on the draft and blank invoices are enough.

## 2. Package and naming

| Item | Value |
|---|---|
| Composer | `nowo-tech/invoice-kit-bundle` (MIT) |
| Namespace / bundle | `Nowo\InvoiceKitBundle` / `NowoInvoiceKitBundle` |
| Configuration root | `nowo_invoice_kit` |
| Twig namespace / translation domain | `@NowoInvoiceKitBundle` (the `@NowoInvoiceKit` alias was removed in 0.3.0) / `NowoInvoiceKitBundle` (en, es, it, fr, pt, de, nl) |
| FormKit profile | `invoice_kit` |
| Routes | `nowo_invoice_kit_*`; loaders `nowo_invoice_kit_ui` (invoices), `nowo_invoice_kit_settings_ui` (settings) and `nowo_invoice_kit_api` |
| Tables | `<prefix>invoice*` (prefix `doctrine.table_prefix`, default `nowo_`) |
| PHP / Symfony | `>=8.2 <8.7` / `^7.4 \|\| ^8.0` |

## 3. Layers

```
src/Domain/Value/      value objects (final readonly, validated in the constructor)
src/Domain/Enum/       enums
src/Domain/Tax/        InvoiceTotalsCalculator, TaxRuleResolver, Rounding (pure, integer only)
src/Domain/Numbering/  NumberFormat (validate / scope / render)
src/Domain/Model/      Invoice (aggregate root), InvoiceLine, InvoiceTaxGroup, Sequence, StoredDocument,
                       InvoiceDelivery, InvoiceSettings, IssuerRecord, IdempotencyRecord (plain PHP, XML mapping)
src/Domain/Port/       host ports (§5)
src/Domain/Read/       read models
src/Domain/Event/      events (ids and value objects only)
src/Domain/Exception/  domain exceptions (§15 codes)
src/Application/       public services (§6), inputs, application ports (store, transaction runner)
src/Api/               the operations layer (principal, grant, reach, operation enum, call / result, codes, operations)
src/Infrastructure/    Doctrine (stores, runner, metadata listener, immutability guard), crypto, Symfony (DI,
                       controllers, forms, commands, security, default port adapters)
src/Bridge/ReportKit/  PDF renderer on ReportKit's closed runner (optional package)
src/Bridge/DoctrineEncrypt/  secret box on DoctrineEncrypt's encryptors (optional package)
```

`Domain` imports no Symfony, Doctrine or HTTP class; `Application` and `Api` only `Psr\*` and the transaction contract;
only `Bridge\*` imports optional packages. Deptrac checks the layers (REQ-ARCH-002).

## 4. Value objects and enums

All in `Nowo\InvoiceKitBundle\Domain\Value`, `final readonly`, validated in the constructor.

| Value object | Rule |
|---|---|
| `TenantRef`, `ActorRef` | Opaque host ids, 1 – 128 bytes UTF-8, no control or format characters, no edge whitespace, never trimmed or folded, compared with `===`; `TenantRef::default()` |
| `InvoiceId` | Canonical lower-case UUID (the kit makes UUIDv7) |
| `Currency` | ISO 4217 code and exponent (0, 2 or 3) from a bundled table; unknown codes refused |
| `Money` | `int $minor` + `Currency`; no float |
| `Quantity` | `int $e4` (ten-thousandths), `> 0`, at most 9 999 999.9999 |
| `Percent` | `int $e4` (21 % = `210000`), 0 – 100 % |
| `TaxId` | value as typed (≤ 32), comparison key (upper case, no spaces / dots / dashes / slashes), country, `TaxIdKind` |
| `PostalAddress` | two lines (≤ 200), postal code (≤ 20), city, region (≤ 100), country (alpha-2, required) |
| `Iban` | normalised, mod-97 and country length checked; `masked()` for logs and lists, `last4()` |
| `IssuerProfile` | legal name, trade name, `TaxId`, `PostalAddress`, e-mail, phone, `?Iban`, BIC, holder, payment terms (days), default notes, legal footer, default withholding (block B), logo data URI; `missingFields()` (required: legal name, tax id, address line 1, postal code, city, country) |
| Logos (issuer and brand) | `data:image/png;base64,…` or `data:image/jpeg;base64,…` only, checked by their magic bytes, at most 512 KiB (`IssuerProfile::isLogo()`); SVG is refused (it cannot be sanitised safely for the PDF renderer), as are GIF, WebP and remote URLs |
| `CustomerSnapshot` | legal name, address, `?TaxId` (required for a business at issue), e-mail, `CustomerKind`, natural person, recargo flag (block B), locale |
| `CustomerRef`, `SourceRef` | `type` (`^[a-z][a-z0-9_.-]{0,63}$`) + opaque id, written `type:id` |
| `InvoiceSeries` | `DocumentType`, key (`^[a-z][a-z0-9_-]{0,31}$`), label (one line ≤ 100), number format (§9) |
| `IssuedInvoiceRecord` (`Domain\Read`) | the invoice frozen inside the issue unit: the issue participant's input; block B adds `rectificationKind` (`I` / `S` / null, the VeriFactu `TipoRectificativa`), `rectificationCause` (`R1` – `R4`) and `rectifiedInvoices` (list of `RectifiedInvoiceRef`: number + issue date) |
| `ViesResult` (block B) | `ViesStatus { Valid; Invalid; Unavailable }`, consultation id (one line ≤ 64, optional), checked-at instant; `unavailable()` |
| `InvoiceNumber` | rendered number (≤ 60 of `A-Za-z0-9/._-`), series key, period key, counter value |
| `ExchangeRate` | units of a non-euro currency per euro as `int $perEurE6`, date, source `ecb` / `manual` |
| `DocumentHash` | lower-case SHA-256 hex |
| `RenderedPdf` | bytes starting with `%PDF-`, ≤ 10 MiB, hash computed on construction |
| `InvoiceBrand` | name, logo data URI, two colours |
| `AuditEntry` | tenant, actor, action `invoice.*`, instant, invoice id and number, codes / counts / field names only, channel |
| `SourceDocument`, `SourceLine` | what a source provider gives (lines, currency, customer reference, total) |
| `InvoiceOutgoingMail`, `InvoiceSentMailRef` | the e-mail handed to the host's sender and its answer |
| `SecretContext` | tenant + purpose a sealed secret is bound to |
| `ReminderSettings` (block D2) | enabled (default false), days before the due date (0 – 60, 0 none), every N days after it (1 – 90, default 7), at most M reminders in total, the one before the due date included (1 – 12, default 3), subject (one line ≤ 200) and body (≤ 10 000) templates or null; `nextStep()`, `afterCount()`, `dueWindows()`, `dueOn()` (§9c) |
| `PaymentView`, `PaymentOutcome`, `ReminderOutcome` (`Domain\Read`, block D) | a payment row (date, signed amount, EUR counter-value, method, reference, actor, origin, void); the invoice's status / paid / outstanding / version after a payment write and `replayed`; a reminder's step and state |

Enums (`Domain\Enum`): `DocumentType { Invoice; Rectifying; Proforma }` (block B drafts and issues all three; a
rectifying draft is only made from its original, §9b),
`Lifecycle { Draft; Issued; RectifiedPartially; Voided; Cancelled; Converted; Withdrawn }` with
`Lifecycle::allows(InvoiceAction)` / `allowsFor(DocumentType, InvoiceAction)`, `RectificationKind { Differences; Full }`,
`RectificationCause { R1; R2; R3; R4 }`, `ViesStatus`, `DeliveryStatus`, `PaymentStatus`, `PdfStatus { None; Pending; Stored; Failed }`,
`TaxCategory { Standard; Exempt; NotSubject; ReverseCharge }`, `SupplyKind { Goods; Services }`,
`TaxScenario { Domestic; IntraEuB2b; IntraEuB2c; Export }`, `ExemptionCode { E1 … E6 }`, `VerifactuStatus`
(`PdfStatus` also has `Removed`: deleted after the retention period, hash kept),
`InvoicePermission { View; Issue; Manage; AmountsView }`, `CustomerKind`, `TaxIdKind`, `RenderMode { Final; Draft }`,
`InvoiceAction` (block D adds `Pay`: an issued or partially rectified invoice; `Refund`: also a voided one),
`PaymentMethod { Transfer; Card; Cash; DirectDebit; Gateway; Other }`, `PaymentOrigin { Manual; Gateway }`,
`ReminderStatus { Pending; Sent; Failed; Skipped }` (block D).

## 5. Host ports

All in `Nowo\InvoiceKitBundle\Domain\Port`, configured by service id, each with a safe default; the host never
overrides a bundle service. Signatures use scalars, value objects, enums and read models only (REQ-ARCH-001).

| Port | Default | Purpose |
|---|---|---|
| `InvoiceTenantResolverInterface::current(): ?TenantRef`, `timeZoneOf(TenantRef): string` | single tenant `default`, PHP zone | the tenant of the call (null ⇒ 404) and its zone (issue date) |
| `InvoiceFeatureGateInterface::isEnabled(TenantRef)` | `feature.default_enabled` (false) | FR-001, off ⇒ 404 everywhere |
| `InvoiceActorResolverInterface::current(): ?ActorRef` | the signed-in user's identifier | who acts (null ⇒ 404) |
| `InvoiceAccessCheckerInterface::isGranted(InvoicePermission, TenantRef, ActorRef)` | the `security.*_roles` lists | the host maps its own permission keys |
| `InvoiceIssuerProviderInterface::issuerOf(TenantRef): ?IssuerProfile` | the kit's storage (`issuer.storage: kit`) | Q-IK-4 |
| `InvoiceSeriesProviderInterface::seriesFor(TenantRef, DocumentType)`, `defaultSeriesKey(TenantRef, DocumentType)` | one series `default` per type on `series.defaults` | the catalogue; the kit owns the counters (Q-IK-2). Rules: series of another document type and series with an invalid format are ignored; the first series of a duplicate key wins; formats may use `{SERIES}` (the key upper-cased); numbers are unique per tenant across types and series, so a host catalogue should refuse overlapping formats with `NumberFormat::overlaps()` |
| `InvoiceCustomerProviderInterface::search()`, `snapshot()`, `contacts()` | none (typed customer) | Q-IK-5; a draft with a customer reference is re-read through `snapshot()` before the issue unit (missing or hidden ⇒ 422 `INPUT_001` `customer`) |
| `InvoiceSourceProviderInterface::type()`, `document(TenantRef, SourceRef): ?SourceDocument` (tag `nowo_invoice_kit.source`, autoconfigured) | none (blank invoices) | quotes, deals; no dependency on their package |
| `InvoiceTaxIdValidatorInterface::validate(string, string): TaxIdCheck` | bundled pure validator (ES NIF / NIE / CIF checksums, EU VAT formats) | FR-003 |
| `InvoiceTaxRateCatalogueInterface::rates(string, DateImmutable): list<TaxRateOption>` | ES 21 / 10 / 4 / 0 % (RE 5.2 / 1.4 / 0.5 / 0); empty elsewhere (any rate) | FR-010 |
| `InvoiceExchangeRateProviderInterface::perEur(Currency, DateImmutable): ?ExchangeRate` | none (typed on the draft) | Q-IK-12 |
| `InvoiceViesCheckerInterface::check(string $country, string $vatNumber): ViesResult` (block B) | `NullViesChecker`: always `unavailable` | FR-023; asked outside every write unit (draft create / edit, before issue unit 1) for a business customer with a tax id in another EU member state; the number is passed without its country prefix (`EL` for Greece); a throw counts as `unavailable`. The host's adapter (the gateway keys stay on the host) answers within its own timeout |
| `InvoiceBrandProviderInterface::brandOf(TenantRef): InvoiceBrand` | neutral brand | PDF and e-mail branding |
| `InvoiceDocumentRendererInterface::render(InvoiceDocument, InvoiceBrand, RenderMode): RenderedPdf` | ReportKit bridge with `documents.report_kit: true`; else none (documents stay `failed`) | FR-011 |
| `InvoiceDocumentStoreInterface::put()`, `get()`, `remove()` | database blob, insert-only; `remove()` only after the retention period (Q-IK-18, the redaction command of a later release) | Q-IK-19 |
| `InvoiceMailSenderInterface::send(InvoiceOutgoingMail): InvoiceSentMailRef` | Symfony Mailer adapter with `mail.symfony_mailer.enabled`; else none (503 `INV_009`) | FR-012 |
| `InvoiceAuditSinkInterface::record(AuditEntry)` | PSR log line | FR-015 |
| `InvoiceSecretBoxInterface::seal()`, `unseal()` | libsodium XChaCha20-Poly1305 with `secrets.keys`, bound to tenant + purpose; `Bridge\DoctrineEncrypt\DoctrineEncryptInvoiceSecretBox` for DoctrineEncrypt. With `issuer.storage: kit` the container build fails when neither a box nor keys are configured | IBAN at rest |
| `InvoiceIssueParticipantInterface::participate(IssuedInvoiceRecord): VerifactuStatus` | none (`off`) | runs **inside** issue unit 1 on the same connection and transaction (never its own commit); any exception rolls the unit back (the number is returned), retryable storage errors replay the whole unit; its answer becomes `verifactu_status`. Block C's VeriFactu bridge chains the record here |
| `InvoiceActorDirectoryInterface::profiles(TenantRef, list<string>)` | none (ids) | names on pages |
| `InvoicePaymentLinkProviderInterface::linkFor(TenantRef, InvoiceId, Money $outstanding): ?string` (block D3, `payments.link_provider`) | none (no link) | the host's online *Pay* link (its pay page, gateway and keys; the kit stores no gateway secret and moves no money); asked outside every unit for an invoice that can be paid with something outstanding; only an absolute `https://` URL ≤ 2048 without spaces, quotes or control characters is shown; a throw counts as none (logged) |

Application port (not for hosts to call, replaceable per bucket): `Application\Port\InvoiceRateLimiterInterface::consume(bucket,
key)` — the buckets of `rate_limits.*` (§10).

## 6. Public services

All in `Nowo\InvoiceKitBundle\Application`, typed by interface. Every call resolves tenant → feature gate → actor →
permissions itself, per call (404 on any refusal by default).

| Interface | Methods | Permissions |
|---|---|---|
| `InvoiceDraftServiceInterface` | `createBlank(DraftInput)`, `createFromSource(SourceRef, ?DraftInput)`, `update(id, DraftInput, expectedVersion)`, `delete(id, expectedVersion)`, `previewNumber(DocumentType, ?seriesKey)`, `previewPdf(id)`, `changeInternalNotes(id, ?notes, expectedVersion)` | issue + amounts_view |
| `InvoiceIssuerServiceInterface` | `issue(id, expectedVersion, IssueOptions): IssueOutcome` (`IssueOptions(confirmOverInvoicing, confirmViesFailure)`; `IssueOutcome::$warnings`: `over_invoicing`, `vies_invalid`, `vies_unavailable`) | issue + amounts_view |
| `RectificationServiceInterface` (block B) | `createDraft(InvoiceId $original, RectificationInput): InvoiceView` (kind, cause, series, lines of a draft by differences, notes) | issue + amounts_view |
| `ProformaServiceInterface` (block B) | `convertToInvoice(InvoiceId): InvoiceView` (the invoice draft), `withdraw(InvoiceId)` | issue + amounts_view |
| `DeliveryServiceInterface` | `send(id, SendInput): DeliveryOutcome`, `canSend()` | issue + amounts_view |
| `InvoiceReaderInterface` | `list(InvoiceListQuery)`, `get(id)`, `pdf(id)` (rate-limited), `sourceLedger(SourceRef)`, `series(DocumentType)`, `seriesInUse(DocumentType): list<SeriesUsage>` (every key with documents, archived ones included) | view + amounts_view |
| `InvoiceReaderInterface::counts(CustomerRef): CustomerInvoiceSummary` | counts per lifecycle / payment, unsent, overdue (360° panel); `amounts` per currency only with amounts_view | view |
| `InvoiceTotalsBySeriesInterface` | `totals(InvoiceFilter): list<InvoiceSeriesTotals>` (D-20261129-24, §15a) | view + amounts_view |
| `InvoiceSettingsServiceInterface` | `get()`, `update(SettingsInput, expectedVersion)`, `updateIssuer(IssuerInput, expectedVersion)` | manage (0.3.0+; no amount on the settings) |
| `InvoicePaymentServiceInterface` (block D) | `record(InvoiceId, PaymentInput, expectedVersion)`, `markPaid(InvoiceId, DateImmutable, PaymentMethod, expectedVersion, idempotencyKey, ?reference)`, `void(paymentId, expectedVersion)` → `PaymentOutcome`; `list(InvoiceId): list<PaymentView>`, `payLink(InvoiceId): ?string`; `recordFromGateway(TenantRef, InvoiceId, Money, gateway, reference, idempotencyKey, ?DateImmutable $paidOn)`, `refundFromGateway(…, ?DateImmutable $refundedOn)` (the host's webhook: explicit tenant, system actor) | writes issue + amounts_view; reads view + amounts_view |
| `InvoiceReminderServiceInterface` (block D2) | `dueFor(TenantRef, DateImmutable $today, int $limit = 100): list<InvoiceId>`, `send(TenantRef, InvoiceId): ReminderOutcome`, `stuckCount(TenantRef, int $minutes = 30): int` (explicit tenant, system actor, the gate applies) | none (the host's scheduler) |
| `InvoicePersonalDataInterface` | `export(TenantRef, ?CustomerRef, emails, taxIds)`, `onErasure(TenantRef, ?CustomerRef, emails, taxIds)`, `exportActor(TenantRef, actorId)`, `onActorErasure(TenantRef, actorId, pseudonym)` | none (the host's GDPR flow) |

`InvoiceListQuery` = the shared `InvoiceFilter` (types[], lifecycles, deliveries, payments, overdue, customer,
series keys (≤ 50, pattern-checked, historic keys allowed), issue date range, currency, source, text) + sort, direction,
page, rows per page.

## 7. Tables

Prefix `<p>` (default `nowo_`). Ids `CHAR(36)` UUIDv7; `tenant_id VARCHAR(128)` and every id / key / number / hash
column compared exactly, the actor columns `created_by` / `issued_by` / `updated_by` / `voided_by` included since 0.5.0
(binary NO PAD collation on MySQL / MariaDB, set by the metadata listener); instants
`DATETIME(6)` UTC; dates `DATE` in the tenant's zone; amounts `BIGINT` minor units; rates `INT` e4.

| Table | Content |
|---|---|
| `<p>invoice` | the aggregate: type, lifecycle, series key + label snapshot, number / period key / counter value (null while draft), issue / operation / due dates, currency and exponent, locale, tax scenario, source and customer references, customer snapshot columns, issuer snapshot (`issuer_snapshot` JSON, `issuer_iban_sealed`), payment terms, customer notes, legal mentions, internal notes, totals, rate and EUR counter-values, delivery, payment (block D fills it), document status and hash, VeriFactu status (block C), version, audit columns. Unique `(tenant_id, number)` and `(tenant_id, document_type, series_key, period_key, sequence_value)` |
| `<p>invoice` (block B, 0.4.0) | `rectifies_invoice_id`, `rectified_number`, `rectified_issue_date`, `rectification_kind`, `rectification_cause` (a rectifying invoice's original, snapshot), `proforma_id` (the pro-forma an invoice came from), `converted_invoice_id` (the invoice a pro-forma became), `vies_status`, `vies_consultation_id`, `vies_checked_at`, `vies_overridden`, `recargo_override`, `withholding_choice_e4` (the draft's own withholding choice; `withholding_rate_e4` is the applied rate); index `(tenant_id, rectifies_invoice_id)`. `rectified_total_minor` holds the cumulative reduction of an original (positive when its rectifying invoices lowered it) |
| `<p>invoice_line` | lines of an invoice (position, description, supply kind, quantity e4, unit price, discount, rounded base, tax category / rate / exemption, recargo rate, withholding flag, references) |
| `<p>invoice_tax_group` | the frozen tax groups of an issued invoice (PK invoice + group key) |
| `<p>invoice_sequence` | the kit-owned counters, PK `(tenant_id, document_type, series_key, period_key)`, `next_value`, `last_issue_date` (chronology guard) |
| `<p>invoice_document` | the stored PDFs, insert-only, with SHA-256 |
| `<p>invoice_delivery` | the sends (recipients as JSON text plus an NFC, lower-cased match key, actor, mail reference, `redacted_at`) |
| `<p>invoice_settings` | per-tenant retention years and e-mail template |
| `<p>invoice_issuer` | the kit-stored issuer (fields JSON, `iban_sealed`, `iban_last4`, payment terms, version) |
| `<p>invoice_idempotency` | API write outcomes per tenant + key + operation (`api.idempotency_hours`) |
| `<p>invoice` (block D, 0.5.0) | `last_reminder_step` (null: no reminder yet); `paid_minor` / `outstanding_minor` / `payment_status` are written by the payments |
| `<p>invoice_payment` (block D) | one payment (amount > 0) or refund (< 0): date (tenant's zone), signed `amount_minor` in the invoice's currency, `amount_eur_minor` at the invoice's frozen rate (null for euro / no rate), method, reference (≤ 140, no detected card number), actor, origin, `idempotency_key` + `request_hash`, `created_at`, `voided_at` / `voided_by`. Unique `(tenant_id, origin, idempotency_key)`, index `(tenant_id, invoice_id, created_at)`. Never deleted or edited: voided (and its reference cleared by the retention redaction) |
| `<p>invoice_reminder` (block D2) | one reminder step of an invoice: `step` (0 before the due date, 1… after it), `due_on`, `status`, `recipient_count`, `mail_ref`, `created_at`, `sent_at`. Unique `(tenant_id, invoice_id, step)`; no address, subject or body |
| `<p>invoice_settings` (block D2) | `reminders_enabled` (default false), `reminder_days_before`, `reminder_every_days`, `reminder_max`, `reminder_subject`, `reminder_body` |

No foreign key to host tables (ids only). The exact DDL per platform is in [UPGRADING.md](UPGRADING.md).

## 8. Status machine

```
Lifecycle      draft ──issue──▶ issued        (C: cancelled)
               invoice: issued ─rectifying issued─▶ rectified_partially ─…─▶ voided (full, or the remainder exactly)
               pro-forma: issued ─convert─▶ converted   issued ─withdraw─▶ withdrawn
                 │
               delete (hard; no number, no gap)
Delivery       not_sent ──send──▶ sent (each send recorded; re-send keeps sent)
PdfStatus      none (draft) ─issue─▶ pending ─store─▶ stored     pending ─render error─▶ failed ─retry─▶ stored
               stored ─retention (later release)─▶ removed (hash kept)
               markDocumentStored(): only from pending / failed; stored with the same hash = no-op, another hash = refused
Payment        outstanding = total − rectified − paid on an invoice; paid = the sum of the live payments and refunds
               (block D). Derived in the write that moves it: nothing paid ⇒ unpaid; outstanding < 0 ⇒ refundable
               (only after a rectifying invoice: no customer credit); outstanding = 0 ⇒ paid; else partially_paid.
               0 on a rectifying invoice and a pro-forma (they take no payment)
Overdue        derived: issued, outstanding > 0, due date < today in the tenant's zone
```

`Lifecycle::allowsFor(DocumentType, InvoiceAction)` is the one table services, pages and the API use (409 `INV_002`):
`rectify` only an invoice (`issued` or `rectified_partially`), `convert` / `withdraw` only an issued pro-forma, `send`
anything issued except `cancelled` / `withdrawn`, `pay` (block D) only an invoice `issued` or `rectified_partially`,
`refund` (and a payment's void) also a `voided` invoice. `allows()` is the invoice column.

## 9. Numbering and the issue

**Series** come from the host port per document type; the draft stores `series_key` and the `series_label` snapshot. A
key outside the catalogue is refused (422 `INV_004`); a draft of a series removed later cannot be issued until another
is chosen; issued documents keep their number and label.

**Number formats**: tokens `{YYYY}`, `{YY}`, `{MM}` (the issue date in the tenant's zone), exactly one counter `{NUM}` /
`{NUM:n}` (1 ≤ n ≤ 10), literals `[A-Za-z0-9/._-]`; `{MM}` needs a year token; the longest rendering ≤ 60. The period
key is the rendering with `#` for the counter (`F{YYYY}-{NUM:5}` → `F2026-#`): yearly / monthly resets follow from the
format, a changed format starts a new scope.

**Issue** (Q-IK-3) is two write units with the render between them:

```
Before unit 1 (no lock): rate limit `issue`; issuer read (missing fields ⇒ 422 INV_003 with the list); the customer
  snapshot re-read through the customer port when the draft has a customer reference (missing / hidden ⇒ 422);
  a non-euro invoice of a Spanish issuer needs a rate (none ⇒ 422 INV_003 `missing: [rate]`); an `ecb` rate dated
  another day than the issue date is re-fetched from the exchange-rate port for the issue date, **once per issue
  attempt**, and the port's answer is frozen even when its date is earlier than the issue date (the latest published
  ECB rate on a weekend or a holiday is the previous business day's: a Saturday issue freezes Friday's rate, no loop);
  when the port has none, the draft's rate is kept. A typed rate is `manual` and kept. Series resolved.
Unit 1 "issue" (transaction-doctrine write unit; replayed on deadlock / lock wait):
  1. SELECT invoice FOR UPDATE (id and tenant, === re-check); draft and version = expected, else 409 INV_001 / INV_002.
  2. Recompute lines, tax groups, totals and mentions with the pure calculator under the issuer's scenario.
  3. Sequence row: insert-if-absent (next_value = 1), SELECT … FOR UPDATE; issue_date = today in the tenant's zone
     (Q-IK-13); last_issue_date > issue_date ⇒ 409 INV_013 (chronology); value = next_value;
     UPDATE next_value + 1, last_issue_date = issue_date.
  4. Render the number; SELECT 1 … WHERE tenant_id = ? AND number = ? (exact): taken ⇒ 409 INV_005 (details
     `reason: series_overlap`), nothing written, audited `invoice.number_taken` after the rollback. Numbers are unique
     per tenant across document types and series: the counter rolls back, so the series keeps failing until the host
     changes an overlapping format (`NumberFormat::overlaps()` lets a catalogue refuse them).
  5. Snapshot issuer and customer (re-read before the unit), freeze mentions, refresh the series label snapshot from
     the resolved series (D-20261129-24), write number / dates / groups, lifecycle = issued, pdf_status = pending.
  6. Issue participant (`InvoiceIssueParticipantInterface`, block C): same connection and transaction; its answer is
     `verifactu_status`; a failure rolls the unit back.
  7. Flush, commit (a rollback returns the number: gapless).
After commit: events and audit (the rate source of the frozen rate included).
Render (no transaction): InvoiceDocumentRendererInterface::render(frozen InvoiceDocument, brand, Final).
Unit 2 "store document": SELECT invoice FOR UPDATE; pending or failed ⇒ store bytes (insert-only) + sha256,
  pdf_status = stored; already stored ⇒ no-op. A render failure ⇒ pdf_status = failed, logged;
  `nowo:invoice-kit:documents:render` retries. Send needs pdf_status = stored.
```

Lock order: invoice row → sequence row. **Preview** of the next number reads the sequence without a lock
("approximate"). The unique keys back the gapless proof against a racing writer.

### 9b. Rectifying invoices, pro-formas, VIES (block B)

**Rectifying invoice** (FR-020 / FR-021). `RectificationServiceInterface::createDraft()` reads the original without a
lock (a rectifying invoice or a pro-forma ⇒ 422 `INV_015`, a voided original ⇒ 422 `INV_014`, a draft ⇒ 409 `INV_002`)
and inserts the rectifying draft in its own unit with the original's id, number and issue date (snapshot), customer,
currency, rate, VIES answer, withholding rate (as applied, 0 when none), recargo choice and tax scenario (forced: the
draft is priced under the original's treatment, whatever the customer or VIES says later). By differences the lines
are typed (negative prices allowed); full copies the original's lines with the unit prices and amount discounts
negated (with the tax and recargo rates the original's issue froze on them), which the symmetric rounding turns into
exactly the original's totals negated; a full one is only possible for an original never rectified (`issued`,
`rectified_total = 0`; else 422 `INV_014` `error.rectification_full_partial`, checked at the draft and again under
the original's lock at the issue: an increase followed by a full one would leave a voided invoice still owed).
A rectifying invoice is validated and priced under the rate catalogue of its original's issue date (not today's), and
a full one's lines are never re-checked against a catalogue. Edits refuse another customer,
currency, rate or tax choice (422 `error.rectifying_fixed`) and, on a full one, other lines (`error.rectifying_full_lines`).
A rectifying invoice cannot be rectified in v1 (owner decision 2026-12-24). The **issue** of a rectifying draft skips the
customer re-read, the rate re-fetch, VIES, over-invoicing and the negative-total refusal, and adds to unit 1, right
after step 1: `SELECT original FOR UPDATE` and its re-read under the lock (`HINT_REFRESH`), then before the sequence row
`Invoice::recordRectification()`: the original must still allow `rectify` (409 `INV_002`; voided ⇒ 422 `INV_014`), share
the currency, and `|rectified_total − rectifying total| ≤ original total` (422 `INV_014`, nothing drawn); the original
becomes `rectified_partially`, or `voided` when full or when the remainder is rectified exactly; its outstanding
follows. Its payment status only moves once something was paid (block D): nothing left ⇒ `paid`, below zero ⇒
`refundable`; an original never paid keeps `unpaid`, and a voided one (annulled, not paid) is left out of the payment
buckets and filters, so block D can tell `paid` from annulled. Lock order: rectifying draft → original → sequence row. The participant receives `rectificationKind` `I`
(both kinds; substitution `S` is not issued in v1), the cause and the rectified invoice. Audit `invoice.rectified`
(ids, numbers, kind, cause; no amount), event `InvoiceRectified`.

**Pro-forma** (FR-022). A draft of type `proforma` (its own series, default `P{YYYY}-{NUM:5}`), issued with the same
units but never through the issue participant (no fiscal value, no VeriFactu record), outstanding 0, never in the
amounts of `counts()`, never counted against its source (`sourceLedger()`, the over-invoicing check). `convertToInvoice()` inserts an invoice draft (customer, lines
as typed, source, currency, rate, tax choices, `proforma_id`; default invoice series; priced under today's rules) and
flushes it, then locks the pro-forma, re-checks it is still issued and moves it to `converted` with
`converted_invoice_id` (a concurrent conversion waits on the lock and is refused, its insert rolled back).
`withdraw()` locks it and moves it to `withdrawn`.

**VIES and the intra-EU reverse charge** (FR-023). For an issuer inside the EU VAT area and a business customer with a
tax id in another member state inside it, the VIES port is asked outside the units on every draft create / edit and
again before issue unit 1. On a draft: `valid` ⇒ scenario `intra_eu_b2b` (every line reverse charge at 0 %, goods `E5`,
services `N2` for VeriFactu), anything else ⇒ domestic VAT, with the answer stored (`vies_*` columns, a warning on the
page). At the issue the answer is checked again under the draft's lock: a reverse charge that appears or disappears
against the draft's stored scenario answers 422 `INV_016` (`error.vies_changed`), unless `confirmViesFailure` asks for
the reverse charge on a failed answer: then it applies, `vies_overridden` is stored and `invoice.vies_overridden` audited
(the status only; never the VAT number). A failed answer on a domestic draft keeps domestic VAT with the warning
`vies_invalid` / `vies_unavailable`. Legal mentions per supply kind: `mention.intra_eu_goods`, `mention.reverse_charge`.
The mentions cite Law 37/1992 for a Spanish issuer; any other issuer gets the Directive 2006/112/EC wording only
(`mention.eu.*`, and the generic exemption mention for exempt lines). The VIES port receives the VIES member-state
code (`EL` for Greece).

**Withholding and recargo** (FR-024). The IRPF withholding is offered for a Spanish issuer and a Spanish business
customer: the draft's own choice (`withholding_choice_e4`, typed in percent; kept even while withholding is not
offered) or else the issuer's default withholding, on the lines marked `subjectToWithholding`; the rate the pricing
applied is `withholding_rate_e4` (null when none). The recargo de equivalencia applies to the domestic standard-rate
lines when the draft's choice (`recargo_override`; a "yes" counts for a business customer only) or else the customer
snapshot's flag says so, at the catalogue's recargo rate for the line's VAT rate (bundled ES: 5.2 / 1.4 / 0.5 %). The
issue freezes both in the lines (each line's applied category, rate, recargo rate and exemption), the groups and the
totals. `IssuedInvoiceRecord::$totalMinor` is the amount payable after the withholding; `grossMinor()` (bases + VAT +
recargo) is the VeriFactu `ImporteTotal`; `surchargeMinor` and `withholdingMinor` carry both amounts. For a non-euro
invoice with EUR counter-values, `totalEurMinor` is the EUR payable and `grossEurMinor` the EUR gross (EUR net + VAT +
recargo); `withholdingEurMinor()` is their difference. The recargo choice needs a business customer: without a
customer no recargo applies (the price and the page agree). A pro-forma's lines are never frozen (no fiscal value):
they stay as typed, its page and PDF apply its scenario when shown, and `convertToInvoice()` copies the typed tax so
the invoice draft re-applies its own scenario (a VIES answer or customer that changed since the pro-forma).

**Payments and counts.** A rectifying invoice, a pro-forma and a voided invoice are never in a payment bucket of
`counts()` nor matched by the list's payment filter (a rectifying invoice is settled through its original, a pro-forma
has nothing to collect, a voided invoice is annulled).

### 9c. Payments, reminders and the Pay link (block D)

**Payments** (D1, FR-040). `InvoicePaymentServiceInterface::record()` takes a payment (amount > 0) or a refund
(amount < 0) of an invoice in its own currency (another currency is refused, never converted: 422 `INPUT_001`
`error.payment_currency`), dated in the tenant's zone, not after today and not before the invoice's issue date (422
`INPUT_001` `paid_on` `error.payment_date_before_issue`: an advance belongs on a pro-forma), with a method, an optional
reference (one line ≤ 140; **best-effort detection, do not enter card data**: digit runs broken only by one or two
spaces, no-break spaces, dots, dashes, underscores or slashes are read as one; IBANs are left out (a listed country
code at the start of a word, with that country's exact length, passing mod-97); a whole run of 13 – 19 digits with a
known card prefix for its length that passes the Luhn check refuses the reference. Not detected, by design so ordinary
bank, SEPA and invoice references are never refused: a card glued to other digits, and a card dressed as a valid
IBAN) and an
idempotency key (1 – 128 visible ASCII characters), unique per tenant **and origin** (a manual key never meets a gateway
event's; the payment pages only accept their own `ui-` + 32 hex digit keys). One write unit:

```
1. SELECT invoice FOR UPDATE and its re-read under the lock (the existing row; no shared or range lock, no locking
   read before the insert).
2. The payment of the key in its origin, by a plain read: the same request (SHA-256 of invoice, amount, method,
   reference, origin and, for manual payments only, the date: a gateway redelivery on another day still replays) ⇒
   the first payment answers (`replayed`, nothing written, no audit, no event); another ⇒ 422 IDEMP_002.
3. The version (409 INV_001; the gateway door has none), the issue date, the type and lifecycle (409 INV_002), the
   currency, then the
   amount on the locked row: above the outstanding amount ⇒ 422 INV_017 (no customer credit in v1); a refund beyond
   what was paid ⇒ 422 INV_018.
4. Insert the payment row; paid, outstanding and payment status move in the same transaction (§8).
```

Two calls with one key that both pass step 2 meet on the unique `(tenant_id, origin, idempotency_key)` row: the loser is rolled
back and answers the winner's payment (or `IDEMP_002`). `markPaid()` is one payment of the whole outstanding amount
(nothing outstanding ⇒ 422 `INV_017` `error.nothing_outstanding`). `void()` (a mistake) locks the payment's invoice,
re-reads the payment, marks it voided (`voided_at`, `voided_by`; the row stays) and moves the amounts back; a void that
would leave less than nothing paid answers 422 `INV_018` (void the refunds first); an already voided payment 409
`INV_002`. A pro-forma, a rectifying invoice and a draft take no payment (409 `INV_002`); a voided invoice takes refunds
and voids only. `refundable` appears only when a rectifying invoice lowered an invoice below what was paid. Each payment
keeps its EUR counter-value at the invoice's frozen rate (the rate of the issue, with the issue's formula
`mulDiv(minor, 10^(8 − exponent), per_eur_e6)`; never the rate of the payment day), so the payments of an invoice add up
to its own EUR amounts. `InvoicePaid` fires on every move into `paid` (a payment, or the void of a refund).

**The gateway webhook** (D3). The host's webhook calls `recordFromGateway()` for a collected payment and
`refundFromGateway()` for a refund it made (amount > 0, stored negative, at most what was paid: `INV_018`): explicit
tenant, the system actor of `payments.system_actor`, method and origin `gateway`, dated by the event (`$paidOn` /
`$refundedOn`, the tenant's date; null: today), reference `<gateway>:<reference>` (gateway `^[a-z][a-z0-9_-]{0,31}$`,
reference one line ≤ 100, no card number). The idempotency key is the gateway's event id, in the gateway's own
namespace: a redelivery (also on a later day) answers the first payment. When the kit refuses a payment the money has
already been captured, so the webhook must act on each refusal (nothing is recorded):

| Refusal | Cause | What the host does |
|---|---|---|
| 422 `INV_017` | less or nothing outstanding (a double payment, a Pay link from an old e-mail, a manual payment recorded meanwhile) | refund the difference at the gateway, or alert finance |
| 409 `INV_002` | the invoice takes no payment (voided, rectified in full, a pro-forma) | refund at the gateway |
| 422 `INPUT_001` `amount` `error.payment_currency` | another currency than the invoice's | refund at the gateway |
| 422 `INPUT_001` `reference` | the gateway reference is not one line ≤ 100, or reads as a card number | send the gateway's own id (never card data); if it is one, record it under another reference, or refund |
| 422 `INPUT_001` `paid_on` | the event date is after today or before the invoice's issue date (in the tenant's zone; the kit never moves it) | convert the event's instant to the tenant's date; else record it with the issue date by hand or refund |
| 422 `IDEMP_002` | the event id was used for another request | a bug on the host (two events under one id): alert |
| 404 | gate off, or no such invoice in the tenant | alert; never retry blindly |

The host's pay page must re-read the outstanding amount (`InvoiceReaderInterface::get()`) before it charges, since a
Pay link in an e-mail outlives the amount it was made for. Per-organisation gateway keys are the host's (Beacon's own
block): the kit exposes the port and the doors only.

**Reminders** (D2, FR-041). Off until the tenant enables them in the settings (`manage`). At most `max` reminders in
total: step 0 is one reminder `days_before` days before the due date (0: none, and never once overdue) and counts
towards `max`; steps 1 … `max` (or `max − 1` with step 0) follow the day after the due date and every `every_days` days
after that; a late sweep sends the latest step reached once, never a burst. `dueFor(tenant, today, limit)` lists the
invoices with a step due (issued or partially rectified invoices, something outstanding, a due date, a stored PDF, not
redacted), by due date: the step windows are filtered in the query (`ReminderSettings::dueWindows()`, one due-date
range per last recorded step), so invoices waiting for their next interval never fill the page of the ones due.
`send(tenant, invoice)` runs as the system actor:

```
1. The Pay link (D3) by a plain read, outside every unit.
2. Claim unit: SELECT invoice FOR UPDATE + re-read; the step due now re-computed on the locked row; recipients = those
   of the invoice's last delivery not redacted; INSERT the reminder row (pending, or skipped without recipients) and
   move `last_reminder_step`; the stored PDF is re-hashed (a mismatch rolls the claim back and answers 500).
   The claim commits BEFORE the mail is handed over: a retried or concurrent sweep never sends a step twice (the
   unique (tenant, invoice, step) row is the backstop).
3. The mail after the commit (the stored PDF attached; the tenant's templates or the kit's translated texts).
4. Record unit: the reminder `sent` with the sender's reference and a delivery row of kind `reminder` (the send count
   does not move), audit `invoice.reminder_sent`; a refused mail leaves it `failed` (the step stays used). A final lock
   conflict here answers CONFLICT_002 (the mail already left).
```

A process that dies between the claim and the record unit leaves the reminder `pending`: it is never re-sent (at most
once per step) and `stuckCount()` reports those older than a grace period, for 7 days (one crash does not fail every
later sweep). The console command
`nowo:invoice-kit:reminders:send --tenant=<id> [--limit=100] [--dry-run] [--stuck-minutes=30]` sweeps one tenant
(schedule it daily per tenant); it prints counts only and exits 1 when a reminder failed or reminders are stuck pending. Tokens of the reminder
templates: those of the send e-mail plus `{outstanding}` and `{pay_link}`.

**Pay link** (D3, FR-042). With `payments.link_provider`, the invoice page shows the host's link for an invoice that can
be paid, and the send and reminder e-mails get the `{pay_link}` token (a body without it gets the kit's translated
*Pay online* line appended). The stored PDF is immutable: the link is never printed on it.

## 10. Concurrency

Every write is one transaction-doctrine write unit on the kit's entity manager (private `nowo_invoice_kit` by default;
with `entity_manager: null` the runner begins / flushes / commits itself, refuses to start with pending host changes,
rolls back and detaches only the kit's entities). The kit never flushes, clears, resets or closes the host's entity
manager; a closed private manager is reset before the next unit. Side effects (events, audit, mail, render) run after
the commit. Final lock conflicts answer **409 `CONFLICT_001` + `Retry-After` + `X-Conflict-Code`**, or `CONFLICT_002`
without `Retry-After` when an earlier unit of the request already committed (the issue's unit 2 after unit 1).

| Write path | Control | Conflict |
|---|---|---|
| Draft create | insert only | — |
| Draft edit / internal notes | invoice `FOR UPDATE`, version compared, lines replaced as a set | 409 `INV_001` |
| Draft delete | invoice `FOR UPDATE`, draft, version | 409 `INV_001` / `INV_002` |
| Issue | §9 | `CONFLICT_001`; unit 2 ⇒ `CONFLICT_002` |
| Issue of a rectifying invoice (block B) | §9b: draft `FOR UPDATE` → original `FOR UPDATE` + re-read → cumulative limit → sequence row; no shared or range lock | `CONFLICT_001`; 422 `INV_014` |
| Rectifying draft create (block B) | plain read of the original, then insert only (the limit is the issue's) | — |
| Pro-forma convert (block B) | plain read, insert of the invoice draft + flush, then pro-forma `FOR UPDATE` + re-check | 409 `INV_002` |
| Pro-forma withdraw (block B) | pro-forma `FOR UPDATE` | 409 `INV_002` |
| Send | claim unit (invoice `FOR UPDATE`, stored PDF) → mail after commit → record unit (delivery inserted) | 409 `INV_011`, 503 `INV_009` |
| Settings / issuer | upsert (insert with PK catch, then version) | 409 `INV_012` |
| Payment / refund / mark as paid (block D) | invoice `FOR UPDATE` + re-read → key by plain read (replay) → version and rules on the locked row → insert; unique key backstop | `CONFLICT_001`; 409 `INV_001`; 422 `INV_017` / `INV_018` / `IDEMP_002` |
| Payment void (block D) | plain read of the payment, then its invoice `FOR UPDATE` + payment re-read → update of the void columns | `CONFLICT_001`; 409 `INV_001` / `INV_002`; 422 `INV_018` |
| Reminder (block D2) | claim unit (invoice `FOR UPDATE` + re-read, reminder row inserted) → mail after commit → record unit | `CONFLICT_001`; record unit ⇒ `CONFLICT_002` |

**Rate limits** (`rate_limits.{send,preview,issue,pdf,api}`: `{limit, interval}` on Symfony RateLimiter, or `limiter`:
a host `RateLimiterFactory` service id; per tenant + actor, the API per token): 429 + `Retry-After`, code `RATE_001`.
Defaults: send 20 / hour, preview 30 / minute (each preview runs the PDF renderer), issue 60 / minute, pdf 120 / minute,
api 600 / minute.

## 11. Immutability

1. **Domain**: every fiscal mutator of `Invoice` (`changeSeries`, `changeCustomer`, `changeHeader`, `changeRate`,
   `retotal`, `issue`) calls `assertDraft()` and throws `InvoiceLockedException` (409 `INV_002`). Issued-only mutators:
   `markDocumentStored`, `markDocumentFailed`, `recordDelivery`; any state: `changeInternalNotes`, `forgetCustomerRef`.
2. **Persistence guard** (on the kit's entity manager only): an `onFlush` listener refuses any change of a fiscal column
   of an invoice that was issued before the flush, and any insert / update / delete of `invoice_line` or
   `invoice_tax_group` rows of such an invoice (a draft's issue flush may insert its groups); `invoice_document` is
   insert-only. Block B lets an issued document change only by the lifecycle moves of its type: an invoice
   `issued → rectified_partially`, `issued | rectified_partially → voided` (with `rectified_total_minor`,
   `outstanding_minor` and `payment_status`), a pro-forma `issued → converted` (with `converted_invoice_id`) and
   `issued → withdrawn`, a rectifying invoice none; every other lifecycle change of an issued document is refused (the
   guard keys the moves by `document_type`). The only two other exceptions: `Invoice::redactCustomer()` (the customer snapshot columns, allowed only in the
   flush that sets `redacted_at`) and `Invoice::markDocumentRemoved()` (stored → removed, the stored row deleted in the
   same flush); both belong to the retention redaction of a later release. Block D: an issued invoice's `paid_minor`,
   `outstanding_minor`, `payment_status` and `last_reminder_step` are writable; an `invoice_payment` row is never
   deleted and changes only by its void (`voided_at` / `voided_by`, once) or by the retention redaction of its
   reference (to null, alone).
3. **PDF**: every download re-hashes the stored bytes; a mismatch answers 500, logs critically, audits
   `invoice.document_tampered` and never serves the bytes.
4. No route or service re-renders an issued invoice.

## 12. Tax engine and rounding

```
line base     = round(qty_e4 × price × (1 000 000 − pct_e4) / 10^10)   with a percent discount
              = round(qty_e4 × price / 10 000) − discount_minor        with an amount discount
group key     = (tax category, VAT rate, recargo rate, exemption code)
group base    = Σ line bases;  group tax = round(base × rate_e4 / 10^6);  group recargo = round(base × re_e4 / 10^6)
withholding   = round(Σ bases of the lines subject to it × rate_e4 / 10^6)        (block B sets the rate)
total         = Σ bases + Σ taxes + Σ recargo − withholding
round(x)      = half away from zero, exact integer arithmetic (overflow refused as error.total_too_large)
EUR value     = round(x × 10^(8 − exponent) / rate_per_eur_e6), per group, summed
```

Scenarios (`TaxRuleResolver`): **domestic** (same country, or a customer in another EU state without a valid VIES
answer, §9b) keeps each line's category and catalogue rate; exempt lines need an exemption code and reason. **Export**
(customer outside the EU VAT area: outside the EU, or the Canary Islands, Ceuta and Melilla by postal code) puts every
line at 0 %: goods exempt `E2`, services not subject `N2`, with the legal mention. Lines with a standard category must
use a rate of the issuer country's catalogue when it has one. An amount discount larger than the line's gross is
refused. **Intra-EU B2B** (block B, a valid VIES answer or a confirmed failed one): every line reverse charge at 0 %,
goods `E5`, services `N2`, with the mention per supply kind. Recargo and withholding: §9b. A draft's lines are stored
as typed (the scenario's rules are applied when priced and on the draft preview); the issue freezes the applied tax
onto them (an invoice or a rectifying invoice; a pro-forma stays typed), and the issued page and PDF read the frozen
lines.

**Exchange rate source**: a rate from the host's exchange-rate port is stored as `ecb`; a rate given on the draft (form,
API) is always stored as `manual`, whatever source the caller claims; both are audited (`invoice.rate.set`, source
only).

## 13. PDF and hash

`InvoiceDocument` is the only renderer input: issuer and customer blocks from the snapshots, lines, groups, totals, EUR
counter-values and rate, payment instructions (the IBAN unsealed only for the render), due date, payment terms, notes,
legal mentions (translated into the customer's locale, else `documents.default_locale`). Block B: the heading per type
(invoice, rectifying invoice, pro-forma); a pro-forma carries the legend "no fiscal value"; a rectifying invoice the
rectified invoice's number and issue date, the kind and the cause; the recargo column of the groups when one applies;
the withholding line with its rate. The final render is stored
once (insert-only, SHA-256); downloads serve the stored bytes after the hash re-check (`Content-Disposition` with the
sanitised number, `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`). The draft preview uses the same
template with a DRAFT watermark and no number, never stored. Template: `@NowoInvoiceKitBundle/pdf/invoice.html.twig`
(overridable).

## 14. Access

- `security.access_roles` (view), `issue_roles`, `manage_roles`, `amounts_roles` (`[ROLE_ADMIN]` each),
  `security.access_checker` (a host `InvoiceAccessCheckerInterface`), `security.allow_unauthenticated` (dev / demo
  only, refused in prod), `security.deny_status` (404 by default, Q-IK-20).
- **Every** read, page, PDF and API call needs `view` **and** `amounts_view`; writes need `issue` + `amounts_view`;
  settings need `manage` alone (0.3.0+; before: `manage` + `amounts_view`), because nothing on the settings page,
  its forms, its flashes or `InvoiceSettingsView` is an amount (issuer, masked IBAN, payment-terms days, retention,
  mail texts with tokens such as `{total}` only). A missing tenant, a gate off, no actor, a missing or other tenant's invoice:
  404. A missing permission: `deny_status`.
- The host maps its keys in its checker, for example `crm.invoices.view` / `.issue` / `.manage` and
  `crm.amounts.view`.

## 15. API operations and agent tools

**Segment** `<api.prefix>/invoicing/v1` (Q-IK-1; `api.prefix` default `/api`); container parameters
`nowo_invoice_kit.api_prefix` and `nowo_invoice_kit.api_path` for `security.yaml`. `api.enabled` turns the operations
layer on (`Api\InvoiceApiOperations`, the in-process door for MCP host tools); `api.http.enabled` adds the JSON routes
(both off by default, Q-IK-24). Catalogue: [`tests/Contract/invoicing-api-v1.json`](../tests/Contract/invoicing-api-v1.json);
details, signatures and shapes in [API.md](API.md). JSON writes need `Content-Type: application/json` (415
`INPUT_002`) plus `Idempotency-Key` (POST) or `If-Match` (PATCH / DELETE / issue): a cross-site form can send neither,
which is the API's CSRF rule (the session-authenticated API included).

`InvoiceApiPrincipal`: actor, grant (`InvoiceApiLevel` `view|issue|manage` + ticks `amounts` (required on every
operation), `destructive`, `fiscal`), reach (every tenant or a list), token id / name, channel (`api` / `mcp`). Order of
checks: off / out of reach / gate off / missing ⇒ 404 `ACCESS_001`; grant ⇒ 403 `TOKEN_001`; person ⇒ `ACCESS_002`
answered with `deny_status`. Writes on an existing invoice need `If-Match: "<version>"` (412 `VERSION_001`); every POST
needs `Idempotency-Key` (stored `api.idempotency_hours` per tenant + key + operation; another body ⇒ 422 `IDEMP_002`).

| Operation | Tool | Level / ticks |
|---|---|---|
| `invoices.list` (filters: type, lifecycle, delivery, payment, overdue, customer, `series_key` (repeatable, ≤ 50, pattern-checked, historic keys allowed), dates, currency, source, q) | `invoice_list` | view + amounts |
| `invoice.get` | `invoice_get` | view + amounts |
| `invoice.pdf` (metadata + hash; bytes only on HTTP) | `invoice_pdf_info` | view + amounts |
| `series.list` (+ next-number preview) | `invoice_series_list` | view + amounts |
| `series.totals` (D-20261129-24) | `invoice_series_totals` | view + amounts |
| `source.ledger` | `invoice_source_ledger` | view + amounts |
| `draft.create` / `draft.update` | `invoice_draft_create` / `invoice_draft_update` | issue + amounts |
| `draft.delete` | `invoice_draft_delete` | issue + amounts + destructive |
| `invoice.issue` | `invoice_issue` (off on MCP unless `api.mcp.allow_fiscal`) | issue + amounts + fiscal |
| `invoice.send` | `invoice_send` (off on MCP unless `api.mcp.allow_fiscal`) | issue + amounts + fiscal |

Codes: `INV_001` stale (409), `INV_002` not allowed in this state (409), `INV_003` issuer incomplete (422, `missing`),
`INV_004` series unknown (422), `INV_005` number taken (409), `INV_009` sending unavailable (503), `INV_011` PDF not
ready (409, Retry-After), `INV_012` settings stale (409), `INV_013` chronology (409), block B: `INV_014` rectification limit (422), `INV_015` not rectifiable (422), `INV_016`
VIES answer changed (422), block D: `INV_017` above the outstanding amount (422), `INV_018` refund beyond what was paid
(422), `IDEMP_002` also for a payment key reused with another request (422); `INPUT_001` (422, `errors`),
`INPUT_002` media type (415), `INPUT_003` unknown operation (404), `IDEMP_001` / `IDEMP_002`, `VERSION_001` (412),
`ACCESS_001` / `ACCESS_002`, `TOKEN_001` (403), `RATE_001` (429), `CONFLICT_001` / `CONFLICT_002`.

### 15a. Series grouping (D-20261129-24)

The totals by series take the same `InvoiceFilter` as the list (drafts excluded when it names no lifecycle) and run one
grouped query. A row: `{seriesKey, seriesLabel, count, perCurrency: [{currency, count, net, tax, surcharge,
withholding, total}]}` (surcharge and withholding filled from block B). Label rule: the current catalogue label of the
key, else the label snapshot of its latest document. `seriesInUse()` lists every key with documents (archived ones
included) for the series filter. Lists, the invoice page and the PDF show the label snapshot. Messages are
static English; no id, name or amount in an error.

## 16. UI routes

The list filters come from the URL: each one that cannot be read (a date that is not exactly a real `YYYY-MM-DD`, a value
no longer offered) shows its error, and the list no rows, never a wider list; an unknown sort, direction or page size
shows its error and keeps the default. The series filter offers the keys in use of every document type.

Two loaders (with `ui.enabled`), each mounted by the host where it wants: `nowo_invoice_kit_ui` (the invoices) and
`nowo_invoice_kit_settings_ui` (the settings page; no routes with `ui.settings_page: false`). UiKit pages, FormKit
forms, CSRF on every POST, dialogs loaded on demand; preview, issue, send and PDF are rate-limited.

| Route | Path | Methods | Permission |
|---|---|---|---|
| `nowo_invoice_kit_list` | `/invoices` (q, type, lifecycle, delivery, payment, series_key[], from, to, currency, sort, direction, page, per_page) | GET | view |
| `nowo_invoice_kit_new` | `/invoices/new?source=<type>:<id>` | GET, POST | issue |
| `nowo_invoice_kit_show` | `/invoices/{id}` | GET | view |
| `nowo_invoice_kit_edit` | `/invoices/{id}/edit` | GET, POST | issue |
| `nowo_invoice_kit_preview` | `/invoices/{id}/preview.pdf` | GET | issue |
| `nowo_invoice_kit_issue` | `/invoices/{id}/issue` | GET, POST | issue |
| `nowo_invoice_kit_pdf` | `/invoices/{id}/pdf` | GET | view |
| `nowo_invoice_kit_send` | `/invoices/{id}/send` | GET, POST | issue |
| `nowo_invoice_kit_delete` | `/invoices/{id}/delete` | POST | issue |
| `nowo_invoice_kit_notes` | `/invoices/{id}/internal-notes` | POST | issue |
| `nowo_invoice_kit_new` with `?type=proforma` (block B) | `/invoices/new?type=proforma` | GET, POST | issue |
| `nowo_invoice_kit_rectify` (block B) | `/invoices/{id}/rectify` (kind, cause, rectifying series, notes; a draft by differences opens on its edit page) | GET, POST | issue |
| `nowo_invoice_kit_convert` (block B) | `/invoices/{id}/convert` (pro-forma → invoice draft) | POST | issue |
| `nowo_invoice_kit_withdraw` (block B) | `/invoices/{id}/withdraw` (pro-forma) | POST | issue |
| `nowo_invoice_kit_payment_new` (block D) | `/invoices/{id}/payments/new` (payment or refund: amount, date, method, reference; a one-time idempotency key in the form) | GET, POST | issue + amounts |
| `nowo_invoice_kit_mark_paid` (block D) | `/invoices/{id}/mark-paid` (date, method, reference) | GET, POST | issue + amounts |
| `nowo_invoice_kit_payment_void` (block D) | `/invoices/{id}/payments/{payment}/void` (a confirmation) | GET, POST | issue + amounts |
| `nowo_invoice_kit_settings` (loader `nowo_invoice_kit_settings_ui`) | `/settings/invoicing` (issuer when kit storage, retention, e-mail template) | GET, POST | manage |

## 17. Configuration

```yaml
nowo_invoice_kit:
    enabled: false
    feature: { default_enabled: false }
    feature_gate: null
    tenant_resolver: null
    actor_directory: null
    audit_sink: null
    issue_participant: null
    doctrine: { entity_manager: nowo_invoice_kit, table_prefix: nowo_ }
    issuer: { storage: kit, provider: null }            # kit | provider
    series:
        provider: null
        defaults: { invoice: 'F{YYYY}-{NUM:5}', rectifying: 'R{YYYY}-{NUM:5}', proforma: 'P{YYYY}-{NUM:5}' }
    customers: { provider: null }
    money: { default_currency: EUR, max_lines: 500 }
    tax: { rate_catalogue: null, tax_id_validator: null, exchange_rates: null, vies_checker: null }   # vies_checker: block B
    documents: { renderer: null, report_kit: false, store: null, default_locale: en, stale_pending_seconds: 300 }
    brand: { provider: null }
    mail: { sender: null, symfony_mailer: { enabled: false, from: null } }
    payments: { link_provider: null, system_actor: system }   # block D: Pay link port; the actor of the sweep and the webhook
    secrets: { box: null, keys: {}, doctrine_encrypt: { profile: null, key_id: v1 } }   # keys: id => base64 32-byte key, from %env()%
    rate_limits:                                        # {limit, interval, limiter}; limit 0 = off
        send: { limit: 20, interval: '1 hour' }
        preview: { limit: 30, interval: '1 minute' }
        issue: { limit: 60, interval: '1 minute' }
        pdf: { limit: 120, interval: '1 minute' }
        api: { limit: 600, interval: '1 minute' }
    retention: { default_years: 6, min_years: 4 }
    ui: { enabled: false, settings_page: true, layout: null }
    api: { enabled: false, prefix: /api, http: { enabled: false, authenticator: null }, mcp: { allow_fiscal: false }, idempotency_hours: 24 }
    security:
        access_roles: [ROLE_ADMIN]
        issue_roles: [ROLE_ADMIN]
        manage_roles: [ROLE_ADMIN]
        amounts_roles: [ROLE_ADMIN]
        actor_resolver: null
        access_checker: null
        allow_unauthenticated: false
        deny_status: 404
    conflict_response: { retry_after: 2 }
```

Unknown keys are refused; formats are validated at compile time with the runtime's `NumberFormat`. Key names follow the
house (`feature_gate`, `audit_sink`, `security.actor_resolver`).

## 18. Events and audit

After the commit, ids and value objects only: `InvoiceDraftCreated`, `InvoiceDraftDeleted`, `InvoiceIssued` (number,
type, source and customer references), `InvoiceRectified` (block B: rectifying id and number, original id and number,
kind, cause, the original's new lifecycle), `InvoiceDocumentStored` (hash), `InvoiceSent` (recipient count); block D:
`InvoicePaymentRecorded` (payment id, signed amount, method, origin, new payment status), `InvoicePaid` (the status
became `paid`: a payment, or the void of a refund), `InvoicePaymentVoided` (payment id, new status), `InvoiceReminderSent` (step, recipient
count); a replayed payment dispatches nothing. Audit keys:
`invoice.draft.created|updated|deleted`, `invoice.notes.updated`, `invoice.issued`, `invoice.over_invoicing_confirmed`,
`invoice.document.stored|failed`, `invoice.document_tampered`, `invoice.number_taken`, `invoice.rate.set` (source),
`invoice.sent`, `invoice.settings.changed` (field names),
`invoice.issuer.changed` (field names); block B: `invoice.rectified` (rectifying id and number, `original`,
`original_number`, `kind`, `cause`), `invoice.vies_overridden` (`status`, the actor), `invoice.proforma.converted`
(`invoice`: the new draft's id) and `invoice.proforma.withdrawn`; `invoice.draft.created` and `invoice.issued` carry the
`type`; block D: `invoice.payment_recorded` / `invoice.payment_voided` (`payment` id, `method`, `origin`, `kind`
payment / refund) and `invoice.reminder_sent` (`step`, `recipients` count). Never line text, amounts, references, card
data, IBANs, VAT numbers or customer data.

## 19. GDPR and retention

Issued invoices are kept for a legal obligation (GDPR art. 6.1.c, erasure exception art. 17.3.b). A subject is matched
by its customer reference, e-mails (snapshot e-mail and delivery recipients, case-insensitive and NFC-normalised, with `Normalizer` from the intl extension or the required
`symfony/polyfill-intl-normalizer`,
through the `customer_email_key` / `recipients_key` columns: NFC, then lower case) or tax ids. `export()` lists its invoices and the deliveries to its
e-mails (only the subject's own addresses, plus the count of other recipients); `onErasure()` (same matchers) deletes its drafts (typed customers included), forgets
the customer reference on its issued invoices (the snapshot stays) and redacts its e-mails from the delivery recipients
(`redacted_at`). `exportActor()` / `onActorErasure()` cover the host's people in `created_by`, `issued_by` and the
deliveries' `actor_id`, and since block D the payments' `actor_id` / `voided_by` (replaced by a pseudonym). Since block
D `export()` lists each invoice's payments with their references (a transfer's wording often names the payer);
`onErasure()` keeps them (an accounting record) and the retention redaction clears them with the customer snapshot
(`InvoicePayment::redactReference()`). Retention: per tenant
(`invoice_settings.retention_years`, default `retention.default_years` 6, minimum 4) after the end of the year of issue;
the nightly redaction command of natural-person customers (`redactCustomer()`, `markDocumentRemoved()`,
`InvoiceDocumentStoreInterface::remove()`, delivery redaction) ships in a later 0.1.x / 0.2 release: no invoice issued
with 0.1.0 reaches the end of its retention before then. The render command (`nowo:invoice-kit:documents:render`)
retries failed documents and pending ones older than `documents.stale_pending_seconds`.

## 20. Worker mode and host kinds

Services are stateless (FrankenPHP worker mode, kernel not reset): no tenant, actor, issuer, series or brand kept across
calls. Both host kinds work: the private entity manager (standard) and the default one (`entity_manager: null`, DDD or
single-manager hosts); XML mapping only; ids to host objects.

## 21. Extension points for later blocks

Block B (0.4.0) is in §9b. The API operations do not carry block B yet (rectify, convert, withdraw, VIES confirmation,
tax choices): a later minor adds them. Block C adds the VeriFactu gateway port,
chained in unit 1 through `InvoiceIssueParticipantInterface` (§9 step 6). Block D (0.5.0) is in §9c; its operations
are not on the API yet (a later minor adds `payment.record`, `payment.void`, `payment.list`). Block E
adds the exports (with the series column of D-20261129-24).

## 22. Differences from the design proposal

- The kit-stored issuer keeps its plain fields in one JSON column (`fields`) next to `iban_sealed` / `iban_last4`, and
  the issuer snapshot on the invoice is one JSON column (`issuer_snapshot`) next to `issuer_iban_sealed`: one row per
  tenant / invoice read whole, no query on single fields.
- Lines and tax groups reference the invoice by id (no ORM association); tax groups are stored at issue only (a draft's
  groups are computed when read).
- Columns of later blocks (rectification, VIES, VeriFactu hash / QR, reminder settings, payments table) are added by
  those blocks with their UPGRADING DDL (block D: `invoice_payment`, `invoice_reminder`, the reminder settings and
  `last_reminder_step`, 0.5.0).
- `InvoiceActorResolverInterface` is a port of its own; `InvoiceAccessCheckerInterface` is the single permission port
  (the per-invoice access event comes later if a host needs it).
- Sending ships a Symfony Mailer adapter; the MailKit bridge, the CRM bridges (customers, quotes, deals, audit sink),
  the SearchKit provider and the retention redaction command follow in 0.1.x / 0.2 (the ports are in place).
- Contract review (2026-11-29): rate limits, `remove()` and `PdfStatus::Removed`, the rate rules, split UI loaders,
  the issue participant, the API contract, customer re-read, the shared `InvoiceFilter` and series totals shape,
  `seriesInUse()`, `NumberFormat::overlaps()`, the chronology guard, GDPR matchers and actor erasure, `counts()`, house
  config names, the DoctrineEncrypt box, stale pending retries, series port rules and the discount bound.
- `series.totals` (`invoice_series_totals`) is an extra read operation for D-20261129-24.
