# Tasks: block B (0.4.0)

- [x] T1 Domain: `RectificationKind`, `RectificationCause`, `ViesStatus`, `ViesResult`, `InvoiceViesCheckerInterface`,
      `NullViesChecker`; `Lifecycle::allowsFor()`; `InvoiceAction::Rectify|Convert|Withdraw`; codes `INV_014` – `INV_016`.
- [x] T2 Aggregate: rectification snapshot, `recordRectification()` (cumulative limit), pro-forma moves, VIES answer,
      tax choices; XML mapping, index, metadata listener, `ImmutabilityGuard` lifecycle moves.
- [x] T3 Tax: `TaxRuleResolver` intra-EU B2B reverse charge, `needsVies()`, `offersWithholding()`, mentions;
      `TaxOptions` (forced scenario, reverse charge, withholding, recargo map); `Pricing`.
- [x] T4 Services: `InvoiceDraftService` (pro-forma, VIES, tax choices, rectifying rules), `InvoiceIssuerService`
      (original lock + limit, VIES at issue, participant record, pro-forma skip), `RectificationService`,
      `ProformaService`, `InvoiceReader` (block B detail, counts), DI and `tax.vies_checker`.
- [x] T5 Read models and PDF: `InvoiceDetail`, `InvoiceDocument`, `InvoiceDocumentGroup`, `InvoiceLineView`,
      `IssuedInvoiceRecord`; templates (legend, rectified invoice, recargo column, withholding rate).
- [x] T6 UI: rectify page, convert / withdraw, new pro-forma, VIES confirmation, withholding / recargo fields, issuer
      default withholding; 7 locales.
- [x] T7 Tests: unit (aggregate, rules, options, VIES helper), Database flows, `RectificationRaceTest`, UI pages.
- [x] T8 Docs: CONTRACT §9b and tables, CONCURRENCY, UPGRADING "To 0.4.0" (DDL per platform), CHANGELOG, SECURITY,
      USAGE, CONFIGURATION.
- [x] T9 Audit ZPM (PR #29): full rectification only of an untouched original (draft + under the lock, race test);
      pro-formas and voided invoices never count against a source; rectifying invoices priced under the original's
      catalogue with frozen recargo rates; `IssuedInvoiceRecord` surcharge / withholding / `grossMinor()`; withholding
      choice column; applied tax frozen on issued lines; payment status after a rectification and payment buckets of
      invoices only; guard moves keyed by type; `EL` to VIES; `as()` on the new services; Directive-only mentions for
      non-Spanish issuers; recargo choice for business customers only.
- [x] T10 Audit ZPM-v (649896d): pro-forma lines are never frozen and their conversion copies the typed tax (the
      invoice draft re-applies its scenario); a never-paid voided original keeps `unpaid` and voided invoices leave
      the payment buckets and filters; `grossEurMinor` / `withholdingEurMinor()` on the issue record; no recargo
      without a customer, in the price and on the page alike.
