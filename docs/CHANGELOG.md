# Changelog

## [Unreleased]

### Added

- 0.1.0, block A: issuer (kit storage with the IBAN sealed, or a host provider), numbering series per document type
  from a host port with kit-owned gapless counters and a chronology guard, drafts (blank or from a host source) with
  lines, the pure integer tax engine (VAT per rate group, domestic and export scenarios, EUR counter-values), the issue
  in two units (number, snapshots, totals, issue participant; PDF rendered after the commit and stored with its
  SHA-256), immutable issued invoices (domain, flush guard, hash re-check), sending through a host mail sender or the
  Symfony Mailer adapter, the source ledger, totals by series, customer counts, GDPR export / erasure, rate limits, the
  UiKit + FormKit pages (two route loaders, 7 locales), the operations layer and the JSON API under
  `<prefix>/invoicing/v1` (off by default), console commands to retry documents and purge idempotency records.
