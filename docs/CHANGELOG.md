# Changelog

## Table of contents

- [[Unreleased]](#unreleased)
- [[0.5.1] - 2027-01-01](#051---2027-01-01)
- [[0.5.0] - 2026-12-24](#050---2026-12-24)
- [[0.4.0] - 2026-12-24](#040---2026-12-24)
- [[0.3.1] - 2026-12-14](#031---2026-12-14)
- [[0.3.0] - 2026-12-14](#030---2026-12-14)
- [[0.2.0] - 2026-12-14](#020---2026-12-14)
- [[0.1.4] - 2026-11-30](#014---2026-11-30)
- [[0.1.3] - 2026-11-30](#013---2026-11-30)
- [[0.1.2] - 2026-11-30](#012---2026-11-30)
- [[0.1.1] - 2026-11-29](#011---2026-11-29)
- [[0.1.0] - 2026-11-29](#010---2026-11-29)

## [Unreleased]

## [0.5.1] - 2027-01-01

### Fixed

- **Invoice list filters.** Every filter says what it filters: the number or customer and the currency have a
  placeholder, and type, status, delivery and payment read "Any type", "Any status", "Any delivery" and "Any payment"
  instead of one "Any" for the four. *From* and *To* are date fields, the rows per page read "25 per page" next to
  Filter and Clear, and the series are check boxes, with no field while no document has a series. Number or customer,
  type, status, payment and the period stay visible; delivery, series, currency, sort and order are under "More
  filters", which opens with the number of active ones when one is set (sort and order filter nothing: they neither
  count nor open it). The fields follow the host's option for the names of the list filters (UiKit 2.96, labels above by
  default). In the 7 languages.
- **The series of every document type can be chosen.** The list shows invoices, rectifying invoices and pro-formas, but
  the filter offered only the series of invoices. `seriesInUse()` still answers for one type.
- **A filter that cannot be read no longer widens the list.** A date that is not one, a value no longer offered (a series
  no longer in use, for example), a text over 100 characters or more than 50 series used to be dropped, some of them with
  every other filter, and the list showed more invoices than asked for. Now the field shows its error and the list no
  rows; when several cannot be read, each shows its own. A date is exactly `YYYY-MM-DD` and exists. A currency that is not
  three letters shows its error too. On PostgreSQL, a date in the year 0000 and a currency with bytes that are not text
  ended in a 500.
- An unknown sort, order or page size shows its error, and the field shows the value that the list uses. A currency in
  small letters (`currency=eur`) is read as `EUR`, and an empty `series_key=` is no filter.

### Changed

- The URL parameters of the list and their `YYYY-MM-DD` dates are the same: links and bookmarks keep working.
- Requires `nowo-tech/ui-kit-bundle` ^2.96.1.
- Development: `igor-php/igor-php` ^0.14.0 allowed and the PHPStan packages updated; `masterminds/html5` 2.15.1 and
  `egulias/email-validator` 4.0.7 in the development locks. The demos use UiKit's form theme and answer
  in the language of the browser.
  Development locks: Symfony 7.4.28 / 8.2.3 patches for the dev-only advisories.

## [0.5.0] - 2026-12-24

### Added

- Block D (0.5.0). **Payments** (D1): `InvoicePaymentServiceInterface::record()` (payment or refund, in the invoice's
  currency, dated in the tenant's zone, method, optional reference), `markPaid()`, `void()` and `list()`; every write
  carries an idempotency key, unique per tenant and origin (a replay answers the first payment; another request with
  the key 422 `IDEMP_002`; the pages accept only their own `ui-` keys), locks
  the invoice row and re-reads it first; above the outstanding amount 422 `INV_017` (no customer credit), a refund or a
  void beyond what was paid 422 `INV_018`, a date before the issue date 422 `INPUT_001`. Paid, outstanding and the payment status (`unpaid`, `partially_paid`,
  `paid`, `refundable` after a rectifying invoice) move in the same transaction; each payment keeps its EUR
  counter-value at the invoice's frozen rate. References refuse detected card numbers (best effort: a whole digit run
  of 13 – 19 digits joined across separators, with a card prefix and the Luhn check; IBANs of listed countries left
  out; longer runs, dates and invoice numbers never refused). Events `InvoicePaymentRecorded`, `InvoicePaid`
  (on every move into paid),
  `InvoicePaymentVoided`; audits `invoice.payment_recorded` / `invoice.payment_voided` (ids, method, origin, kind; no
  amount, reference or card data). Table `<p>invoice_payment`.
- **Reminders** (D2): per-tenant reminder rules on the settings page (off by default: one reminder N days before the
  due date, then every N days after it, at most M in total), `InvoiceReminderServiceInterface::dueFor()` (the step
  windows filtered in the query) / `send()` / `stuckCount()` and the console command
  `nowo:invoice-kit:reminders:send --tenant=<id> [--limit] [--dry-run] [--stuck-minutes]` (reports reminders stuck
  pending, for 7 days); each step is claimed under
  the invoice lock before the mail (at most once), sent to the recipients of the last send with the stored PDF, and
  recorded as a delivery of kind `reminder`; event `InvoiceReminderSent`, audit `invoice.reminder_sent`. Table
  `<p>invoice_reminder`, column `<p>invoice.last_reminder_step`, reminder columns on `<p>invoice_settings`.
- **Pay link** (D3): the port `InvoicePaymentLinkProviderInterface` (`payments.link_provider`) shows the host's online
  payment link on the invoice page and in the send and reminder e-mails (`{pay_link}`, `{outstanding}` tokens; never on
  the stored PDF); `recordFromGateway()` and `refundFromGateway()` for the host's webhook (system actor
  `payments.system_actor`, the event's date, the event id as key: a redelivery on a later day replays), with the
  refusals the webhook must handle documented (CONTRACT §9c). The kit stores no gateway secret.
- UI: payments section on the invoice page (paid, outstanding, the payments with their void), record payment / refund,
  mark as paid and void pages; texts in the 7 locales.

### Changed

- `InvoiceAction::Pay` / `Refund` in `Lifecycle::allowsFor()`; a rectification re-derives the payment status from the
  payments. `InvoicePersonalDataInterface` covers the payments' actors, and `export()` the subject's payments with
  their references (cleared by the retention redaction, kept on erasure). The actor columns (`created_by`,
  `issued_by`, `updated_by`, `voided_by`) compare exactly on MySQL / MariaDB. Schema: UPGRADING "To 0.5.0".

## [0.4.0] - 2026-12-24

### Added

- Block B (0.4.0). **Rectifying invoices**: `RectificationServiceInterface::createDraft()` makes a rectifying draft of
  an issued invoice, by differences (corrective lines, negative prices allowed) or full (the original's lines negated),
  with the cause `R1` – `R4`, in the rectifying series; the issue locks the original, re-reads it and checks the
  cumulative limit per currency (422 `INV_014`), moving it to `rectified_partially` or `voided`. A rectifying invoice
  or a pro-forma cannot be rectified (422 `INV_015`). Audit `invoice.rectified`, event `InvoiceRectified`.
- **Pro-formas**: drafts of type `proforma` (own series), issued without the issue participant, with the "no fiscal
  value" legend; `ProformaServiceInterface::convertToInvoice()` and `withdraw()`.
- **VIES and the intra-EU reverse charge**: the port `InvoiceViesCheckerInterface` (`tax.vies_checker`; default
  `NullViesChecker`, always unavailable); a valid answer applies the reverse charge (goods `E5`, services `N2`, with
  the legal mention per supply kind); a failed one keeps domestic VAT unless the issue confirms the reverse charge
  (`IssueOptions::$confirmViesFailure`, audited `invoice.vies_overridden`); a changed answer at the issue answers 422
  `INV_016`.
- **IRPF withholding** (draft rate or the issuer's default, lines marked subject to it; Spanish issuer and Spanish
  business customer) and **recargo de equivalencia** (the draft's choice or the customer's flag, at the catalogue's
  recargo rate), on the page and the PDF (withholding line with its rate, recargo column).
- `IssuedInvoiceRecord::$rectificationKind`, `$rectificationCause`, `$rectifiedInvoices` for the VeriFactu participant
  (D-20261201-13 C7).
- UI: the rectify page, convert / withdraw actions, a new pro-forma, the VIES confirmation on the issue form, the
  withholding rate and the recargo on the draft form, the withholding flag on the lines, the default withholding on the
  issuer form; texts in the 7 locales.

### Changed

- Draft lines are stored as typed; the scenario's rules are applied when priced and on the draft preview, and the issue
  freezes the applied tax onto the issued lines of invoices and rectifying invoices (pro-formas stay typed and their
  conversion re-applies the invoice's scenario). `invoice.draft.created` and `invoice.issued` carry `type`. `counts()`
  keeps pro-formas and rectifying invoices out of the payment buckets (pro-formas out of the amounts too); the list's
  payment filter matches invoices only; voided invoices are in no payment bucket or filter, and a never-paid original
  keeps `unpaid` (block D moves it from the payments). Sources count an invoice's total less its rectifications; pro-formas never
  count. Schema: new columns on `<p>invoice` (UPGRADING "To 0.4.0").
- `IssuedInvoiceRecord::$totalMinor` is documented as the amount payable after the withholding; new `surchargeMinor`,
  `withholdingMinor`, `withholdingRateE4`, `grossMinor()` (the VeriFactu `ImporteTotal`), `grossEurMinor` and
  `withholdingEurMinor()`.
- **Positional constructor break:** `InvoiceController` takes the required `RectificationServiceInterface` and
  `ProformaServiceInterface` after `$clock`, before the optional `$defaultCurrency` / `$defaultLocale` (only hosts that
  build it by hand; UPGRADING "To 0.4.0" §6).

## [0.3.1] - 2026-12-14

### Fixed

- The issuer form of the settings page no longer clears the default withholding and the logo the host set through
  `InvoiceSettingsServiceInterface::updateIssuer()`: the stored values are carried over (the form has no field for them).

### Security

- `InvoiceSettingsView` (returned by `InvoiceSettingsServiceInterface::get()`) no longer carries the full issuer IBAN: the
  issuer profile in the view has `iban` null and `ibanMasked` stays. A caller with only `manage` could read it through
  the view (ZJL-1).
- Docs: `manage` decides where customers pay and what they read; alert on `invoice.issuer.changed` with `iban` in
  `fields` (SECURITY, UPGRADING "To 0.3.1"). CONFIGURATION explains the retention floor of 4 against the default of 6.

## [0.3.0] - 2026-12-14

### Changed

- Settings: `InvoiceSettingsServiceInterface` (`get`, `update`, `updateIssuer`) and the settings page need
  `InvoicePermission::Manage` alone instead of `manage` + `amounts_view` (CONTRACT §14; requested by Beacon so that
  people such as accounting can keep the issuer, retention and e-mail texts without seeing amounts). Nothing on the
  settings surface is an amount (issuer summary, masked IBAN, payment-terms days, retention, mail texts with tokens
  only); a test renders and saves it with a checker that refuses `amounts_view`. Deny by default stays: without
  `manage` the answer is still `security.deny_status` (404 by default). See UPGRADING "To 0.3.0".

### Removed

- The deprecated Twig namespace `@NowoInvoiceKit` (announced in 0.2.0): use `@NowoInvoiceKitBundle` and
  `@!NowoInvoiceKitBundle`. `TwigNamespacePass` now moves the paths Symfony registers for the derived name (bundle
  views, `templates/bundles/NowoInvoiceKitBundle/`, host `twig.paths` entries for `NowoInvoiceKit`) to
  `@NowoInvoiceKitBundle` in place and in order, so host overrides keep applying.

## [0.2.0] - 2026-12-14

### Deprecated

- The Twig namespace `@NowoInvoiceKit` (use `@NowoInvoiceKitBundle`); the alias is removed in 0.3.0 (see UPGRADING "To 0.2.0").

### Changed

- Doctrine DBAL 3 is no longer supported: `doctrine/dbal` is `^4.0` (and `doctrine/doctrine-bundle` `^2.13 || ^3.0`, the first 2.x with DBAL 4). The typed BIGINT properties need DBAL 4, which returns `int` for BIGINT; on DBAL 3 it returns strings and the ORM would see every loaded issued invoice as changed, so `ImmutabilityGuard` would refuse its flush.
- CI: the dependency-floor job also installs the lowest `doctrine/*` versions and runs the Database suite there.
- Twig namespace is now `@NowoInvoiceKitBundle` (REQ-TWIG-002), registered by `TwigNamespacePass`; `@NowoInvoiceKit` stays as a deprecated alias until 0.3.0 (see UPGRADING "To 0.2.0").
- Demo: Symfony 8.2.
- Docs: table of contents in CONFIGURATION, SECURITY, UPGRADING and API (REQ-DOCS-005); SECURITY has the "Release security checklist (12.4.1)" (REQ-SEC-002); code inventory and README coverage figures refreshed.
- PHPStan: `ignoreErrors` is empty (REQ-CS-006); the Doctrine-hydrated BIGINT/date properties are typed to what the code assigns (the typing relies on DBAL 4 returning `int` for BIGINT).
- Dependencies (2026-12): igor-php 0.12, UiKit 2.83, PHPStan 2.4 (with phpstan-phpunit and extension-installer), Deptrac 4.7.3, Rector 2.9.5 (2.9.2 fails on PHPStan 2.4). ReportKit 0.4 is supported next to 0.3: the dev constraint and the `suggest` entry are `^0.3 || ^0.4`, the bridge needs no change (0.4 only renames its Twig namespace and makes temp directories fail closed); the demos require `^0.4`. No runtime floor changes.

## [0.1.4] - 2026-11-30

Target 0.1.4.

### Fixed

- Issue: the unfilled-placeholder guard of the duplicate-key detection also matches the template verbatim (`'% -.64T'`)
  and the other forms (flags, width, precision; `s`, `T`, `d`, `u`, `lu`, `llu`, `M`, `` `s ``), not only the rendered
  `'%-.64T'`. Only a whole quoted token counts, so a `%` in a tenant id (`my%20shop`, `100% done`) no longer hides a
  real number collision (audits ZFG-I1, ZFM-L1).
- Issue: the MySQL / MariaDB message rule is gated on SQLSTATE 23000: a driver that reports another state is never
  read as a number key (fail-safe). A bare message without a state is still read (audit ZFG-I2).
- `LoggerAuditSink`, `KitIssuerProvider`, `DocumentService` and `InvoiceReader` take `?LoggerInterface $logger = null`
  and fall back to a null logger, so a missing `logger` service (`nullOnInvalid()`) no longer fails with a TypeError
  (audit ZFG-I3). `ConnectionRepairer` (transaction-doctrine) still requires a logger service, which FrameworkBundle
  always provides (audit ZFM-I1).

### Tests

- A MariaDB `sw_KE` case in `DuplicateKeyLocaleTest` runs the real server message on the MariaDB 11.4 CI leg (skipped on
  MySQL, which has no such locale) (audit ZFG-I4).

## [0.1.3] - 2026-11-30

### Fixed

- Issue: a real number collision on MySQL / MariaDB is recognised in every message language. The key name is the last
  quoted token of the message, matched whole (anchored), so translations that put words after it (cs, sk, hu, ja) are
  covered (audit ZFA-I1). MariaDB's broken Swahili message (an unfilled `%-.64T` placeholder, the value in the key
  slot) is never read as a number key: it fails safe with `CONFLICT_001`, and a free-text last key column can no
  longer pass for the number key (audit ZFA-I2).
- API: the logger parameter of `InvoiceApiOperations` is nullable (`?LoggerInterface $logger = null`), so a missing
  `logger` service (`nullOnInvalid()`) no longer fails with a TypeError (audit ZFA-I3).

## [0.1.2] - 2026-11-30

### Fixed

- Issue: `INV_005` and the `invoice.number_taken` audit survive a localised database server (`lc_messages`). The
  duplicate-key message is no longer read by its English words: the SQLSTATE comes from the driver's structured data
  (or the `SQLSTATE[…]` prefix), and only the constraint name is matched, on the first line of a PostgreSQL message
  (the values are in the `DETAIL:` line, never read) and at the end of a MySQL / MariaDB message (after the value). A
  real number collision no longer becomes `CONFLICT_001` + `Retry-After`, and a caller-chosen value still cannot spoof
  the name (audit ZEX-I1).
- GDPR export: the own-address list of an invoice found by its customer reference is the snapshot e-mail's key as
  computed now, not the stored one, so a send to a non-NFC snapshot address stored by 0.1.0 is listed instead of being
  counted under `other_recipients` (audit ZEX-I2).
- API send: a failed release of the claim after a failed hand-over logs a warning (the exception class and the
  operation only: no key, no recipient) through the optional logger; the call still answers `INV_009` (audit ZEX-I4).

### Changed

- `symfony/polyfill-intl-normalizer` is required (it was only there through `symfony/console`), so the NFC e-mail key
  never depends on the intl extension; the `ext-intl` suggestion is dropped (audit ZEX-I3).

## [0.1.1] - 2026-11-29

### Fixed

- API send: a claim unit that is rolled back and replayed (a lock wait or deadlock at its flush) no longer takes
  another call's claim of the same `Idempotency-Key` as its own, which could mail the customer twice. The pending row
  carries a random nonce of the call; a row with another nonce is refused before the mail, and the call answers that
  call's outcome (or `CONFLICT_001` while it is pending). Only the call's own claim is released (audit ZEV-v-L1).
- API send: when the release of the claim fails after a failed hand-over, the call still answers `INV_009`; the claim
  stays pending until the purge (audit ZEV-v-I4).
- Issue: `INV_005` and the `invoice.number_taken` audit are decided by the constraint name (or the SQLite column list)
  of the driver's message only, never by the duplicated values it also holds, so an `Idempotency-Key` such as
  `invoice_number_uniq` no longer turns an idempotency collision into `INV_005` (audit ZEV-v-I1).
- GDPR: the e-mail keys are NFC-normalised (with the intl extension) before lower-casing, so an NFC and an NFD
  spelling of an address match; export and erasure also probe the plain lower-cased form 0.1.0 stored. The
  `customer_email_key` column widens from 254 to 762 characters, so a 254-character address whose lower-case form is
  longer (`İ`) is stored on every engine: see UPGRADING for the ALTER (audit ZEV-v-I2).

### Changed

- `ext-intl` is suggested; the dev image and the CI jobs install it.
- Docs: CONCURRENCY.md, API.md and CONTRACT.md name `api.idempotency_hours` (default 24, 1 to 168) instead of "24 h"
  (audit ZEV-v-I4).

### Tests

- Two-connection send races (`SendClaimRaceTest`): a replayed claim unit after another call claimed (every engine), a
  claim collision (MySQL, MariaDB, PostgreSQL) and a failing release; unit tests of the claim nonce and of the
  duplicate-key messages with look-alike values (audit ZEV-v-I3).

## [0.1.0] - 2026-11-29

### Added

- 0.1.0, block A: issuer (kit storage with the IBAN sealed, or a host provider), numbering series per document type
  from a host port with kit-owned gapless counters and a chronology guard, drafts (blank or from a host source) with
  lines, the pure integer tax engine (VAT per rate group, domestic and export scenarios, EUR counter-values), the issue
  in two units (number, snapshots, totals, issue participant; PDF rendered after the commit and stored with its
  SHA-256), immutable issued invoices (domain, flush guard, hash re-check), sending through a host mail sender or the
  Symfony Mailer adapter, the source ledger, totals by series, customer counts, GDPR export / erasure, rate limits, the
  UiKit + FormKit pages (two route loaders, 7 locales), the operations layer and the JSON API under
  `<prefix>/invoicing/v1` (off by default), console commands to retry documents and purge idempotency records.
- Demos `demo/symfony7` (Symfony 7.4) and `demo/symfony8` (Symfony 8.1): FrankenPHP worker mode, MySQL 8.4, UiKit +
  FormKit, ReportKit PDFs, Symfony Mailer; Playwright e2e of the main path (issuer, draft, issue, PDF, send) and the
  README screenshots; demo smoke in CI.
