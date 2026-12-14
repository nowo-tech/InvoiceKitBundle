# Upgrading

## Table of contents

- [To 0.3.1](#to-031)
- [To 0.3.0](#to-030)
- [To 0.2.0](#to-020)
- [To 0.1.4](#to-014)
- [To 0.1.3](#to-013)
- [To 0.1.2](#to-012)
- [To 0.1.1](#to-011)
- [To 0.1.0 (first release)](#to-010-first-release)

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
