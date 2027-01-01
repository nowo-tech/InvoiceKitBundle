# Upgrading

## Table of contents

- [To 0.5.1](#to-051)
- [To 0.5.0](#to-050)
- [To 0.4.0](#to-040)
- [To 0.3.1](#to-031)
- [To 0.3.0](#to-030)
- [To 0.2.0](#to-020)
- [To 0.1.4](#to-014)
- [To 0.1.3](#to-013)
- [To 0.1.2](#to-012)
- [To 0.1.1](#to-011)
- [To 0.1.0 (first release)](#to-010-first-release)

## To 0.5.1

Patch: the filters of the invoice list. No schema, configuration, API or PHP contract change.

1. **Dependency.** `nowo-tech/ui-kit-bundle` ^2.96.1. Run `assets:install` (or your deploy's equivalent): its stylesheet
   changed and it has a new script.
2. **What changes on screen**, whatever your host says: a text of its own for each filter, date fields for *From* and
   *To*, "25 per page" next to Filter and Clear, check boxes for the series, and delivery, series, currency, sort and
   order under "More filters".
3. **Names inside the fields** (optional): the list follows `nowo_ui_kit.theme.pages.list.filters.names`. With `inside`
   no label shows above a field and the series are one line that opens a list; the default, `above`, keeps the labels.
4. **Links and bookmarks** keep working: same parameters, same `YYYY-MM-DD`. A link with a value that cannot be read (a
   date that is not exactly a real `YYYY-MM-DD`, a series no longer in use, a currency that is not three letters) now
   shows the error of that field and no rows; before, that filter was dropped and the list was wider than the link asked
   for. An unknown sort, order or page size shows its error and the list keeps its default. The series filter offers the
   series of rectifying invoices and pro-formas too, and `currency=eur` is `EUR`.
5. **If you use these pieces**: `InvoiceFilterType` has the new option `with_series` (default `false`: no series field),
   and the message `list.filter.any` is now `any_type`, `any_lifecycle`, `any_delivery` and `any_payment`. Tests that
   select `select[name="series_key[]"]` need `input[name="series_key[]"]`.
6. **Without a CSS framework**, use UiKit's form theme (`twig.form_themes: ['@NowoUiKit/form/nowo_ui_layout.html.twig']`):
   with Symfony's default one and the labels above, the series boxes and their texts have no space between them.

## To 0.5.0

Block D: payments (record, refund, mark as paid, void), payment reminders and the online *Pay* link port. **One schema
change** (two new tables, one new nullable column on `<p>invoice`, six new columns with defaults on
`<p>invoice_settings`, the actor columns compared exactly on MySQL / MariaDB; nothing to backfill) and **one new configuration node** (`payments`, defaults
`link_provider: null`, `system_actor: system`).

1. **Schema.** Write it in a migration (`doctrine:migrations:diff --em=nowo_invoice_kit` generates it from the mapping),
   or run (prefix `nowo_`):

```sql
-- MySQL 8.4
CREATE TABLE nowo_invoice_payment (
  id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin,
  tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin,
  invoice_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin,
  paid_on DATE NOT NULL, amount_minor BIGINT NOT NULL,
  currency VARCHAR(3) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin,
  amount_eur_minor BIGINT DEFAULT NULL, method VARCHAR(16) NOT NULL, reference VARCHAR(140) DEFAULT NULL,
  actor_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin, origin VARCHAR(8) NOT NULL,
  idempotency_key VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin,
  request_hash VARCHAR(64) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin,
  created_at DATETIME(6) NOT NULL, voided_at DATETIME(6) DEFAULT NULL,
  voided_by VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE utf8mb4_0900_bin,
  INDEX nowo_invoice_payment_idx (tenant_id, invoice_id, created_at),
  UNIQUE INDEX nowo_invoice_payment_key_uniq (tenant_id, origin, idempotency_key), PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4;
CREATE TABLE nowo_invoice_reminder (
  id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin,
  tenant_id VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin,
  invoice_id VARCHAR(36) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin,
  step SMALLINT NOT NULL, due_on DATE NOT NULL, status VARCHAR(8) NOT NULL, recipient_count SMALLINT NOT NULL,
  mail_ref VARCHAR(128) DEFAULT NULL, created_at DATETIME(6) NOT NULL, sent_at DATETIME(6) DEFAULT NULL,
  UNIQUE INDEX nowo_invoice_reminder_step_uniq (tenant_id, invoice_id, step), PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4;
ALTER TABLE nowo_invoice ADD last_reminder_step SMALLINT DEFAULT NULL,
  MODIFY created_by VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE utf8mb4_0900_bin,
  MODIFY issued_by VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE utf8mb4_0900_bin;
ALTER TABLE nowo_invoice_issuer MODIFY updated_by VARCHAR(128) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE utf8mb4_0900_bin;
ALTER TABLE nowo_invoice_settings
  ADD reminders_enabled TINYINT DEFAULT 0 NOT NULL, ADD reminder_days_before SMALLINT DEFAULT 0 NOT NULL,
  ADD reminder_every_days SMALLINT DEFAULT 7 NOT NULL, ADD reminder_max SMALLINT DEFAULT 3 NOT NULL,
  ADD reminder_subject VARCHAR(200) DEFAULT NULL, ADD reminder_body LONGTEXT DEFAULT NULL;
-- MariaDB 11.4: the same with COLLATE utf8mb4_nopad_bin
-- PostgreSQL 16 and SQLite compare text exactly already (no collation change)
-- PostgreSQL 16
CREATE TABLE nowo_invoice_payment (
  id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, invoice_id VARCHAR(36) NOT NULL, paid_on DATE NOT NULL,
  amount_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, amount_eur_minor BIGINT DEFAULT NULL,
  method VARCHAR(16) NOT NULL, reference VARCHAR(140) DEFAULT NULL, actor_id VARCHAR(128) NOT NULL,
  origin VARCHAR(8) NOT NULL, idempotency_key VARCHAR(128) NOT NULL, request_hash VARCHAR(64) NOT NULL,
  created_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, voided_at TIMESTAMP(6) WITHOUT TIME ZONE DEFAULT NULL,
  voided_by VARCHAR(128) DEFAULT NULL, PRIMARY KEY (id)
);
CREATE INDEX nowo_invoice_payment_idx ON nowo_invoice_payment (tenant_id, invoice_id, created_at);
CREATE UNIQUE INDEX nowo_invoice_payment_key_uniq ON nowo_invoice_payment (tenant_id, origin, idempotency_key);
CREATE TABLE nowo_invoice_reminder (
  id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, invoice_id VARCHAR(36) NOT NULL, step SMALLINT NOT NULL,
  due_on DATE NOT NULL, status VARCHAR(8) NOT NULL, recipient_count SMALLINT NOT NULL,
  mail_ref VARCHAR(128) DEFAULT NULL, created_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
  sent_at TIMESTAMP(6) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id)
);
CREATE UNIQUE INDEX nowo_invoice_reminder_step_uniq ON nowo_invoice_reminder (tenant_id, invoice_id, step);
ALTER TABLE nowo_invoice ADD last_reminder_step SMALLINT DEFAULT NULL;
ALTER TABLE nowo_invoice_settings
  ADD reminders_enabled BOOLEAN DEFAULT false NOT NULL, ADD reminder_days_before SMALLINT DEFAULT 0 NOT NULL,
  ADD reminder_every_days SMALLINT DEFAULT 7 NOT NULL, ADD reminder_max SMALLINT DEFAULT 3 NOT NULL,
  ADD reminder_subject VARCHAR(200) DEFAULT NULL, ADD reminder_body TEXT DEFAULT NULL;
-- SQLite
CREATE TABLE nowo_invoice_payment (
  id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, invoice_id VARCHAR(36) NOT NULL, paid_on DATE NOT NULL,
  amount_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, amount_eur_minor BIGINT DEFAULT NULL,
  method VARCHAR(16) NOT NULL, reference VARCHAR(140) DEFAULT NULL, actor_id VARCHAR(128) NOT NULL,
  origin VARCHAR(8) NOT NULL, idempotency_key VARCHAR(128) NOT NULL, request_hash VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL, voided_at DATETIME DEFAULT NULL, voided_by VARCHAR(128) DEFAULT NULL, PRIMARY KEY (id)
);
CREATE INDEX nowo_invoice_payment_idx ON nowo_invoice_payment (tenant_id, invoice_id, created_at);
CREATE UNIQUE INDEX nowo_invoice_payment_key_uniq ON nowo_invoice_payment (tenant_id, origin, idempotency_key);
CREATE TABLE nowo_invoice_reminder (
  id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, invoice_id VARCHAR(36) NOT NULL, step SMALLINT NOT NULL,
  due_on DATE NOT NULL, status VARCHAR(8) NOT NULL, recipient_count SMALLINT NOT NULL,
  mail_ref VARCHAR(128) DEFAULT NULL, created_at DATETIME NOT NULL, sent_at DATETIME DEFAULT NULL, PRIMARY KEY (id)
);
CREATE UNIQUE INDEX nowo_invoice_reminder_step_uniq ON nowo_invoice_reminder (tenant_id, invoice_id, step);
ALTER TABLE nowo_invoice ADD COLUMN last_reminder_step SMALLINT DEFAULT NULL;
ALTER TABLE nowo_invoice_settings ADD COLUMN reminders_enabled BOOLEAN DEFAULT 0 NOT NULL;
ALTER TABLE nowo_invoice_settings ADD COLUMN reminder_days_before SMALLINT DEFAULT 0 NOT NULL;
ALTER TABLE nowo_invoice_settings ADD COLUMN reminder_every_days SMALLINT DEFAULT 7 NOT NULL;
ALTER TABLE nowo_invoice_settings ADD COLUMN reminder_max SMALLINT DEFAULT 3 NOT NULL;
ALTER TABLE nowo_invoice_settings ADD COLUMN reminder_subject VARCHAR(200) DEFAULT NULL;
ALTER TABLE nowo_invoice_settings ADD COLUMN reminder_body CLOB DEFAULT NULL;
```

2. **Payments.** `InvoicePaymentServiceInterface` records payments and refunds (`issue` + `amounts_view`). Each write
   needs an idempotency key (a replay answers the first payment). A payment above the outstanding amount answers 422
   `INV_017` (no customer credit in v1); a refund beyond what was paid 422 `INV_018`; a date before the invoice's
   issue date 422 `INPUT_001` `paid_on`. Keys are unique per tenant and origin (manual, gateway); the payment pages
   only accept the keys they made. With `ui.enabled` the routes
   `nowo_invoice_kit_payment_new`, `nowo_invoice_kit_mark_paid` and `nowo_invoice_kit_payment_void` join the
   `nowo_invoice_kit_ui` loader (nothing to mount; give them the access rules of the other invoice pages). Invoices
   issued before 0.5.0 start with nothing paid (`unpaid`), as 0.4.x showed them.
3. **Online payments (optional).** Implement `InvoicePaymentLinkProviderInterface` (your pay page; your gateway and
   its keys stay on the host) and set `payments.link_provider`. Your gateway webhook calls
   `InvoicePaymentServiceInterface::recordFromGateway()` with the tenant, the amount, the gateway name, its reference,
   the event id as idempotency key and the event's date; a gateway refund goes through `refundFromGateway()`. Both run
   as `payments.system_actor`. Handle every refusal (CONTRACT §9c, "The gateway webhook"): the money is already at the
   gateway, so `INV_017`, `INV_002` and a currency mismatch mean a refund there (or an alert). Your pay page must
   re-read the outstanding amount before it charges.
4. **Reminders (optional).** Enable them per tenant on the settings page (off by default) and schedule
   `bin/console nowo:invoice-kit:reminders:send --tenant=<id>` daily for each tenant (it exits 1 when a reminder
   failed or reminders stay `pending` longer than `--stuck-minutes`, default 30, reported for 7 days). "At most M" counts the reminder
   before the due date. Reminders need a mail sender (`mail.sender` or `mail.symfony_mailer`) and go to the recipients of the
   invoice's last send.
5. **Constructors.** `InvoiceController` and `DeliveryService` (final, wired by the bundle) take a new trailing
   optional argument (the payment service, the Pay link helper); `SettingsInput` a trailing `reminders` (null keeps the
   stored rules) and `InvoiceSettingsView` a trailing `reminders` (default: reminders off). `InvoiceStoreInterface` (an application port the kit implements) has new
   methods; a host that decorates it must add them. `InvoicePersonalDataInterface::exportActor()` lists the person's
   payments and `onActorErasure()` pseudonymises their `actor_id` / `voided_by`; `export()` lists the subject's
   payments with their references (kept on erasure, cleared by the retention redaction).
6. **Exact actor columns.** `created_by`, `issued_by` (`<p>invoice`), `updated_by` (`<p>invoice_issuer`) and
   `voided_by` compare exactly now (binary collation on MySQL / MariaDB; the `MODIFY` lines above), so an actor
   erasure never matches another actor id that differs in case or accents.
7. **Not in the API yet.** The `invoicing/v1` operations do not record or void payments.

## To 0.4.0

Block B: rectifying invoices, pro-formas, the VIES port with the intra-EU reverse charge, the IRPF withholding and the
recargo de equivalencia. **One schema change** (new nullable columns and one index on `<p>invoice`; nothing to
backfill) and **one new configuration key** (`tax.vies_checker`, default `null`).

1. **Schema.** Write it in a migration (`doctrine:migrations:diff --em=nowo_invoice_kit` generates it from the mapping),
   or run (prefix `nowo_`):

```sql
-- MySQL 8.4
ALTER TABLE nowo_invoice
  ADD rectifies_invoice_id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
  ADD rectified_number VARCHAR(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
  ADD rectified_issue_date DATE DEFAULT NULL, ADD rectification_kind VARCHAR(12) DEFAULT NULL,
  ADD rectification_cause VARCHAR(2) DEFAULT NULL,
  ADD proforma_id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
  ADD converted_invoice_id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
  ADD vies_status VARCHAR(12) DEFAULT NULL, ADD vies_consultation_id VARCHAR(64) DEFAULT NULL,
  ADD vies_checked_at DATETIME(6) DEFAULT NULL, ADD vies_overridden TINYINT(1) DEFAULT 0 NOT NULL,
  ADD recargo_override TINYINT(1) DEFAULT NULL, ADD withholding_choice_e4 INT DEFAULT NULL;
CREATE INDEX nowo_invoice_rectifies_idx ON nowo_invoice (tenant_id, rectifies_invoice_id);
-- MariaDB 11.4: the same with COLLATE utf8mb4_nopad_bin
-- PostgreSQL 16
ALTER TABLE nowo_invoice
  ADD rectifies_invoice_id VARCHAR(36) DEFAULT NULL, ADD rectified_number VARCHAR(60) DEFAULT NULL,
  ADD rectified_issue_date DATE DEFAULT NULL, ADD rectification_kind VARCHAR(12) DEFAULT NULL,
  ADD rectification_cause VARCHAR(2) DEFAULT NULL, ADD proforma_id VARCHAR(36) DEFAULT NULL,
  ADD converted_invoice_id VARCHAR(36) DEFAULT NULL, ADD vies_status VARCHAR(12) DEFAULT NULL,
  ADD vies_consultation_id VARCHAR(64) DEFAULT NULL, ADD vies_checked_at TIMESTAMP(6) WITHOUT TIME ZONE DEFAULT NULL,
  ADD vies_overridden BOOLEAN DEFAULT false NOT NULL, ADD recargo_override BOOLEAN DEFAULT NULL,
  ADD withholding_choice_e4 INT DEFAULT NULL;
CREATE INDEX nowo_invoice_rectifies_idx ON nowo_invoice (tenant_id, rectifies_invoice_id);
-- SQLite
ALTER TABLE nowo_invoice ADD COLUMN rectifies_invoice_id VARCHAR(36) DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN rectified_number VARCHAR(60) DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN rectified_issue_date DATE DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN rectification_kind VARCHAR(12) DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN rectification_cause VARCHAR(2) DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN proforma_id VARCHAR(36) DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN converted_invoice_id VARCHAR(36) DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN vies_status VARCHAR(12) DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN vies_consultation_id VARCHAR(64) DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN vies_checked_at DATETIME DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN vies_overridden BOOLEAN DEFAULT 0 NOT NULL;
ALTER TABLE nowo_invoice ADD COLUMN recargo_override BOOLEAN DEFAULT NULL;
ALTER TABLE nowo_invoice ADD COLUMN withholding_choice_e4 INTEGER DEFAULT NULL;
CREATE INDEX nowo_invoice_rectifies_idx ON nowo_invoice (tenant_id, rectifies_invoice_id);
```

2. **VIES.** Set `tax.vies_checker` to the service id of your `InvoiceViesCheckerInterface` adapter (the gateway and its
   keys stay on the host; answer `unavailable` on a timeout). Without one every answer is `unavailable`: a business
   customer in another EU member state keeps domestic VAT, as in 0.3.x, unless the person confirms the reverse charge at
   the issue (`IssueOptions::$confirmViesFailure`, the issue form's checkbox), which is audited
   `invoice.vies_overridden`. A draft saved with a valid answer that is no longer valid at the issue (or the other way
   round) answers 422 `INV_016`: review and confirm.
3. **Issue participant (block C).** `IssuedInvoiceRecord` has new trailing properties: `rectificationKind`
   (`I` for both kinds; `S` is not issued in v1), `rectificationCause` (`R1` – `R4`), `rectifiedInvoices` (the
   rectified invoice's number and issue date), `surchargeMinor` (Σ recargo de equivalencia), `withholdingMinor` (the
   IRPF withholding) and `withholdingRateE4`. **`totalMinor` is the amount payable, after the withholding**
   (bases + VAT + recargo − withholding); the VeriFactu `ImporteTotal` is `grossMinor()` (bases + VAT + recargo, the
   withholding not deducted). A participant that mapped `totalMinor` to `ImporteTotal` must switch to `grossMinor()`
   (they only differ when a withholding applies, which 0.3.x could not reach from the UI). For a non-euro invoice
   `grossEurMinor` is the EUR gross and `withholdingEurMinor()` the EUR withholding. A pro-forma never reaches the participant. A host that refused rectifying
   invoices while VeriFactu was on (D-20261201-13 C7) can now chain them as R1 – R4 records with these fields and lift
   that refusal.
4. **New services and routes.** `RectificationServiceInterface` and `ProformaServiceInterface`; with `ui.enabled` the
   routes `nowo_invoice_kit_rectify`, `nowo_invoice_kit_convert`, `nowo_invoice_kit_withdraw` and
   `nowo_invoice_kit_new?type=proforma` are added to the `nowo_invoice_kit_ui` loader (nothing to mount). Give them the
   same access rules as the other invoice pages (`issue` + `amounts_view`).
5. **Behaviour changes.** Draft lines are stored as typed (the scenario's rules are applied when priced and on the draft
   preview): an invoice draft's lines keep their typed rate when its customer changes. The issue freezes the applied
   category, rate, recargo rate and exemption onto the issued lines of an invoice or a rectifying invoice (as 0.3.x
   stored them), so an issued invoice never changes with a later version of the rules; a pro-forma's lines stay typed,
   and its conversion re-applies the invoice's scenario. **Drafts saved before 0.4.0** hold the applied tax, not the typed one: a
   draft of an export or intra-EU customer holds, for example, `E2` / `E5` / `N2` lines; if its customer becomes a
   domestic one the lines keep that exemption without a reason. Re-check (re-type the rate of) such drafts before
   issuing them. `invoice.draft.created`
   and `invoice.issued` carry `type`. `CustomerInvoiceSummary` (`counts()`) counts pro-formas and rectifying invoices by lifecycle only
   (never in the payment buckets; a rectifying invoice's total is in the amounts, a pro-forma's never), and the
   list's payment filter matches invoices only (never a voided one). The outstanding amount of an issued rectifying invoice or pro-forma is
   0; the original carries the rectified amount (`outstanding = total − rectified − paid`). Its payment status stays
   `unpaid` while nothing was paid (block D moves it to `paid` / `refundable` from the payments); a voided invoice
   is in no payment bucket or filter. Against a source (`sourceLedger()`, the over-invoicing check) an invoice counts its total less its
   rectifications (a voided one 0); pro-formas never count. The draft's withholding choice is stored apart from the
   applied rate (`withholding_choice_e4`). A recargo choice of "yes" counts for business customers only (none without a customer). A host override of
   `pdf/invoice.html.twig` or `invoice/show.html.twig` should add the block B parts (see the templates: the pro-forma
   legend, the rectified invoice, the recargo column, the withholding rate).
6. **Constructors.** `IssueOptions`, `DraftInput`, `DraftLineInput`, `IssuedInvoiceRecord`, `InvoiceDetail`,
   `InvoiceDocument`, `InvoiceDocumentGroup`, `InvoiceLineView` and the application services gained trailing optional
   parameters (named arguments keep working). **One positional break:** `InvoiceController` (final, wired by the
   bundle) takes two new required arguments, `RectificationServiceInterface $rectification` and
   `ProformaServiceInterface $proformas`, inserted after `$clock` and before `$defaultCurrency` / `$defaultLocale`; only
   a host that builds the controller by hand must pass them. `TaxRuleResolver::scenario()` takes a third `$reverseCharge` argument (default false).
7. **Not in the API yet.** The `invoicing/v1` operations do not rectify, convert, withdraw nor confirm a VIES failure;
   an API draft is an invoice. The API answers the new 422 codes (`INV_014`, `INV_015`, `INV_016`) where they apply.

## To 0.3.1

No schema change and no configuration key change.

- **`InvoiceSettingsView::$issuer` carries no IBAN any more** (`iban` is `null`; use `ibanMasked`). The full IBAN only
  lives sealed in storage and in the issue snapshot. A host that read the full IBAN from the view must read it from its
  own issuer provider instead.
- **Alert on IBAN changes.** `manage` decides where customers pay: alert on the audit entry `invoice.issuer.changed`
  when its `fields` contain `iban` (see SECURITY).
- Saving the issuer form no longer clears the default withholding and the logo set through the service.

## To 0.3.0

No schema change and no configuration key change.

- **Settings need `manage` alone.** `InvoiceSettingsServiceInterface::get()`, `update()`, `updateIssuer()` and the
  settings page (`nowo_invoice_kit_settings`) no longer ask for `amounts_view`. A host whose `manage` already implied
  the amounts sees no change. A host that relied on the pair `manage` + `amounts_view` to hide the settings from
  non-finance staff may now expose them to manage-only users: map `manage` (`security.manage_roles`, or the `manage`
  answer of your `security.access_checker`) only to the people who may change the issuer, retention and e-mail
  texts, and show your menu entry for the settings on `manage` alone. The settings surface carries no amount, and a
  person without `manage` still gets `security.deny_status` (404 by default).
- **The Twig alias `@NowoInvoiceKit` is removed** (deprecated in 0.2.0). Change every `@NowoInvoiceKit/...` and
  `@!NowoInvoiceKit/...` reference to `@NowoInvoiceKitBundle/...` and `@!NowoInvoiceKitBundle/...`. Overrides in
  `templates/bundles/NowoInvoiceKitBundle/` and `twig.paths` entries registered for `NowoInvoiceKit` keep applying:
  they now serve `@NowoInvoiceKitBundle`.

## To 0.2.0

No schema change. **Doctrine DBAL 4 is now the floor** (`doctrine/dbal` `^4.0`, `doctrine/doctrine-bundle` `^2.13 || ^3.0`): the BIGINT properties of `Invoice` and `InvoiceTaxGroup` are typed `int`, which only holds when DBAL returns integers for BIGINT (DBAL 4). On DBAL 3 it returns strings, the ORM would see every loaded issued invoice as changed and `ImmutabilityGuard` would refuse its flush. A host still on DBAL 3 must upgrade DBAL before this version. The Twig namespace of the bundle templates is now `@NowoInvoiceKitBundle` (REQ-TWIG-002), registered
by the bundle next to the Symfony default `@NowoInvoiceKit`, which stays as a **deprecated alias** that is
removed in 0.3.0. Both names resolve to the same files and to the same host overrides: `twig.paths` entries for
`NowoInvoiceKit`, and `templates/bundles/NowoInvoiceKitBundle/` (also under a custom `twig.default_path`); `@!` reaches
the original through either name. What to do:

- Extend or include the kit's templates as `@NowoInvoiceKitBundle/...` (for example `invoice/show.html.twig`,
  `pdf/invoice.html.twig`); change `@NowoInvoiceKit/...` references and `@!NowoInvoiceKit/...` in your overrides.
- The ReportKit bridge now renders `@NowoInvoiceKitBundle/pdf/invoice.html.twig`; a host that overrides the PDF through
  either name keeps working.

## To 0.1.4

No schema change and no configuration change. The duplicate-key detection (see "To 0.1.3") now reads a MySQL / MariaDB
message only when the driver reports SQLSTATE 23000 (or reports no state). A message is read as broken (and never as
a duplicate number) when it holds a whole quoted unfilled placeholder: the conversions `s`, `T`, `d`, `u`, `lu`,
`llu`, `M` and `` `s ``, with any flags, width or precision, as in MariaDB's `'%-.64T'` or `'% -.64T'`. A `%` inside
the quoted duplicate value (for example a tenant id such as `my%20shop`) is data and does not count. The supported engines are MySQL, MariaDB, PostgreSQL and SQLite (the CI matrix); on another
engine a duplicate may be reported as `CONFLICT_001`. The `logger` parameter of `LoggerAuditSink`, `KitIssuerProvider`,
`DocumentService` and `InvoiceReader` is now nullable.

## To 0.1.3

No schema change and no configuration change. The duplicate-key detection of 0.1.2 (see "To 0.1.2") is now qualified:
it recognises a duplicate by the last quoted key name of the server message, whatever the language
of the message. A MariaDB message whose placeholder was not filled in fails safe: it is reported as `CONFLICT_001`
(a conflict) and never as a duplicate number. The `logger` parameter of `InvoiceApiOperations` is now nullable.

## To 0.1.2

No schema change and no configuration change. `symfony/polyfill-intl-normalizer` is now a direct requirement (run
`composer update nowo-tech/invoice-kit-bundle`): the NFC form of the GDPR e-mail key (see "To 0.1.1") no longer depends
on the intl extension, which is not needed any more (the polyfill is used when it is absent, with the same result).
The duplicate-key detection of the issue no longer depends on the language of the database server's messages (qualified in "To 0.1.3").


## To 0.1.1

One schema change: `customer_email_key` widens from 254 to 762 characters. The GDPR e-mail key is now NFC-normalised
(see below for `Normalizer`) and then lower-cased, and lower-casing can lengthen an address (`İ` becomes two code
points), so a 254-character snapshot e-mail could overflow the old column (an error on MySQL in strict mode and on
PostgreSQL). 762 is 3 × 254, the longest key of an address the kit accepts. Write it in a migration
(`doctrine:migrations:diff --em=nowo_invoice_kit` generates it from the mapping), or run (prefix `nowo_`):

```sql
-- MySQL 8.4
ALTER TABLE nowo_invoice MODIFY customer_email_key VARCHAR(762) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL;
-- MariaDB 11.4
ALTER TABLE nowo_invoice MODIFY customer_email_key VARCHAR(762) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL;
-- PostgreSQL 16
ALTER TABLE nowo_invoice ALTER COLUMN customer_email_key TYPE VARCHAR(762);
-- SQLite: nothing to run (SQLite does not enforce VARCHAR lengths; doctrine:schema:update may rebuild the table)
```

No data migration: the keys 0.1.0 stored are the lower-cased addresses, the same as the new key for every address
typed in NFC (nearly all). For the others, export and erasure also look up the plain lower-cased form of each address
they are given, so a 0.1.0 row is still found with the spelling it was stored with.

The NFC form needs `Normalizer`: the intl extension, or from 0.1.2 `symfony/polyfill-intl-normalizer`, which the bundle
requires. (0.1.1 only suggested `ext-intl`; without a `Normalizer` the key was only lower-cased, as in 0.1.0.)

## To 0.1.0 (first release)

A new bundle: nothing to migrate from. To install:

1. `composer require nowo-tech/invoice-kit-bundle` and register `NowoInvoiceKitBundle` (plus
   `NowoTransactionDoctrineBundle`, `NowoUiKitBundle`, `NowoFormKitBundle` and `TwigExtraBundle` when the pages are on).
2. Declare the private entity manager `nowo_invoice_kit` (or set `doctrine.entity_manager: null` to share the default
   one), then `nowo_invoice_kit: { enabled: true }`.
3. With the kit's issuer storage (default), configure a secret box: `secrets.keys` (from `%env()%`; generate one with
   `php -r 'echo base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_keygen());'`) or `secrets.box` (DoctrineEncrypt
   bridge). The container build fails without one.
4. Create the tables with your migrations (`doctrine:migrations:diff --em=nowo_invoice_kit`). Reference DDL for MySQL
   8.4 / MariaDB (prefix `nowo_`; PostgreSQL uses `TIMESTAMP(6) WITHOUT TIME ZONE`, `BYTEA`, `JSON`, default
   collations):

```sql
CREATE TABLE nowo_invoice (
  id CHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, document_type VARCHAR(12) NOT NULL, lifecycle VARCHAR(20) NOT NULL,
  series_key VARCHAR(32) NOT NULL, series_label VARCHAR(100) NOT NULL, number VARCHAR(60) DEFAULT NULL,
  period_key VARCHAR(64) DEFAULT NULL, sequence_value BIGINT DEFAULT NULL, issue_date DATE DEFAULT NULL,
  operation_date DATE DEFAULT NULL, due_date DATE DEFAULT NULL, issued_at DATETIME(6) DEFAULT NULL,
  issued_by VARCHAR(128) DEFAULT NULL, currency VARCHAR(3) NOT NULL, currency_exponent SMALLINT NOT NULL,
  locale VARCHAR(5) NOT NULL, tax_scenario VARCHAR(12) NOT NULL, source_type VARCHAR(64) DEFAULT NULL,
  source_id VARCHAR(128) DEFAULT NULL, customer_ref_type VARCHAR(64) DEFAULT NULL, customer_ref_id VARCHAR(128) DEFAULT NULL,
  customer_name VARCHAR(200) DEFAULT NULL, customer_tax_id VARCHAR(32) DEFAULT NULL, customer_tax_id_key VARCHAR(32) DEFAULT NULL,
  customer_tax_id_kind VARCHAR(8) DEFAULT NULL, customer_country VARCHAR(2) DEFAULT NULL,
  customer_address_line1 VARCHAR(200) DEFAULT NULL, customer_address_line2 VARCHAR(200) DEFAULT NULL,
  customer_postal_code VARCHAR(20) DEFAULT NULL, customer_city VARCHAR(100) DEFAULT NULL, customer_region VARCHAR(100) DEFAULT NULL,
  customer_email VARCHAR(254) DEFAULT NULL, customer_email_key VARCHAR(762) DEFAULT NULL, customer_locale VARCHAR(5) DEFAULT NULL, customer_kind VARCHAR(8) NOT NULL,
  customer_natural_person TINYINT(1) NOT NULL, customer_equivalence_surcharge TINYINT(1) NOT NULL,
  issuer_snapshot JSON DEFAULT NULL, issuer_iban_sealed VARCHAR(1024) DEFAULT NULL, payment_terms VARCHAR(500) DEFAULT NULL,
  customer_notes LONGTEXT DEFAULT NULL, legal_mentions LONGTEXT DEFAULT NULL, internal_notes LONGTEXT DEFAULT NULL,
  net_minor BIGINT NOT NULL, tax_minor BIGINT NOT NULL, surcharge_minor BIGINT NOT NULL, withholding_rate_e4 INT DEFAULT NULL,
  withholding_minor BIGINT NOT NULL, total_minor BIGINT NOT NULL, rate_per_eur_e6 BIGINT DEFAULT NULL, rate_date DATE DEFAULT NULL,
  rate_source VARCHAR(8) DEFAULT NULL, net_eur_minor BIGINT DEFAULT NULL, tax_eur_minor BIGINT DEFAULT NULL,
  surcharge_eur_minor BIGINT DEFAULT NULL, total_eur_minor BIGINT DEFAULT NULL, delivery_status VARCHAR(8) NOT NULL,
  last_sent_at DATETIME(6) DEFAULT NULL, send_count INT NOT NULL, payment_status VARCHAR(16) NOT NULL, paid_minor BIGINT NOT NULL,
  outstanding_minor BIGINT NOT NULL, rectified_total_minor BIGINT NOT NULL, pdf_status VARCHAR(8) NOT NULL,
  document_hash VARCHAR(64) DEFAULT NULL, verifactu_status VARCHAR(10) NOT NULL, redacted_at DATETIME(6) DEFAULT NULL,
  version INT NOT NULL, created_by VARCHAR(128) NOT NULL, created_at DATETIME(6) NOT NULL, updated_at DATETIME(6) NOT NULL,
  UNIQUE INDEX nowo_invoice_number_uniq (tenant_id, number),
  UNIQUE INDEX nowo_invoice_sequence_uniq (tenant_id, document_type, series_key, period_key, sequence_value),
  INDEX nowo_invoice_list_idx (tenant_id, lifecycle, issue_date, id), INDEX nowo_invoice_series_idx (tenant_id, series_key, issue_date),
  INDEX nowo_invoice_due_idx (tenant_id, payment_status, due_date),
  INDEX nowo_invoice_customer_idx (tenant_id, customer_ref_type, customer_ref_id, issue_date),
  INDEX nowo_invoice_source_idx (tenant_id, source_type, source_id), INDEX nowo_invoice_pdf_idx (pdf_status, issued_at),
  INDEX nowo_invoice_retention_idx (tenant_id, redacted_at, issue_date), PRIMARY KEY (id)
);
CREATE TABLE nowo_invoice_line (
  id CHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, invoice_id VARCHAR(36) NOT NULL, position INT NOT NULL,
  product_ref VARCHAR(128) DEFAULT NULL, sku VARCHAR(64) DEFAULT NULL, description VARCHAR(2000) NOT NULL,
  supply_kind VARCHAR(8) NOT NULL, quantity_e4 BIGINT NOT NULL, unit_price_minor BIGINT NOT NULL,
  discount_percent_e4 INT DEFAULT NULL, discount_minor BIGINT DEFAULT NULL, base_minor BIGINT NOT NULL,
  tax_category VARCHAR(14) NOT NULL, tax_rate_e4 INT NOT NULL, exemption_code VARCHAR(2) DEFAULT NULL,
  exemption_reason VARCHAR(200) DEFAULT NULL, surcharge_rate_e4 INT NOT NULL, subject_to_withholding TINYINT(1) NOT NULL,
  source_line_ref VARCHAR(128) DEFAULT NULL, INDEX nowo_invoice_line_idx (tenant_id, invoice_id, position), PRIMARY KEY (id)
);
CREATE TABLE nowo_invoice_tax_group (
  invoice_id VARCHAR(36) NOT NULL, group_key VARCHAR(40) NOT NULL, tenant_id VARCHAR(128) NOT NULL,
  tax_category VARCHAR(14) NOT NULL, qualification VARCHAR(2) NOT NULL, exemption_code VARCHAR(2) DEFAULT NULL,
  tax_rate_e4 INT NOT NULL, surcharge_rate_e4 INT NOT NULL, base_minor BIGINT NOT NULL, tax_minor BIGINT NOT NULL,
  surcharge_minor BIGINT NOT NULL, base_eur_minor BIGINT DEFAULT NULL, tax_eur_minor BIGINT DEFAULT NULL,
  surcharge_eur_minor BIGINT DEFAULT NULL, PRIMARY KEY (invoice_id, group_key)
);
CREATE TABLE nowo_invoice_sequence (
  tenant_id VARCHAR(128) NOT NULL, document_type VARCHAR(12) NOT NULL, series_key VARCHAR(32) NOT NULL,
  period_key VARCHAR(64) NOT NULL, next_value BIGINT NOT NULL, last_issue_date DATE DEFAULT NULL,
  PRIMARY KEY (tenant_id, document_type, series_key, period_key)
);
CREATE TABLE nowo_invoice_document (
  invoice_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, sha256 VARCHAR(64) NOT NULL, content LONGBLOB NOT NULL,
  byte_size INT NOT NULL, locale VARCHAR(5) NOT NULL, created_at DATETIME(6) NOT NULL, PRIMARY KEY (invoice_id)
);
CREATE TABLE nowo_invoice_delivery (
  id CHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, invoice_id VARCHAR(36) NOT NULL, kind VARCHAR(8) NOT NULL,
  recipients LONGTEXT NOT NULL, recipients_key LONGTEXT NOT NULL, sent_at DATETIME(6) NOT NULL, actor_id VARCHAR(128) DEFAULT NULL, mail_ref VARCHAR(128) DEFAULT NULL,
  redacted_at DATETIME(6) DEFAULT NULL, INDEX nowo_invoice_delivery_idx (tenant_id, invoice_id, sent_at), PRIMARY KEY (id)
);
CREATE TABLE nowo_invoice_settings (
  tenant_id VARCHAR(128) NOT NULL, retention_years SMALLINT NOT NULL, mail_subject VARCHAR(200) DEFAULT NULL,
  mail_body LONGTEXT DEFAULT NULL, version INT NOT NULL, updated_at DATETIME(6) NOT NULL, PRIMARY KEY (tenant_id)
);
CREATE TABLE nowo_invoice_issuer (
  tenant_id VARCHAR(128) NOT NULL, fields JSON NOT NULL, iban_sealed VARCHAR(1024) DEFAULT NULL, iban_last4 VARCHAR(4) DEFAULT NULL,
  payment_terms_days SMALLINT NOT NULL, default_withholding_e4 INT DEFAULT NULL, version INT NOT NULL,
  updated_at DATETIME(6) NOT NULL, updated_by VARCHAR(128) DEFAULT NULL, PRIMARY KEY (tenant_id)
);
CREATE TABLE nowo_invoice_idempotency (
  tenant_id VARCHAR(128) NOT NULL, idem_key VARCHAR(128) NOT NULL, operation VARCHAR(40) NOT NULL,
  request_hash VARCHAR(64) NOT NULL, response JSON NOT NULL, created_at DATETIME(6) NOT NULL,
  INDEX nowo_invoice_idempotency_created_idx (created_at), PRIMARY KEY (tenant_id, idem_key, operation)
);
```

The id, reference, key, number and hash columns use the binary NO PAD collation (`utf8mb4_0900_bin` on MySQL 8,
`utf8mb4_nopad_bin` on MariaDB); the metadata listener declares it, so `doctrine:migrations:diff` writes it.

5. Mount the routes where you want them: `nowo_invoice_kit_ui` (invoices) and `nowo_invoice_kit_settings_ui`
   (settings) with `ui.enabled`, `nowo_invoice_kit_api` with `api.http.enabled`.
6. Schedule `nowo:invoice-kit:documents:render` (every few minutes) to retry documents a renderer failed, and
   `nowo:invoice-kit:api:purge-idempotency` daily when the API is on.
