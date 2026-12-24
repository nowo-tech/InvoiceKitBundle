# Tasks: block D (0.5.0)

- [x] T1 Domain: `PaymentMethod`, `PaymentOrigin`, `ReminderStatus`, `InvoiceAction::Pay|Refund`, codes `INV_017`,
      `INV_018`, `IDEMP_002`; `InvoicePayment`, `InvoiceReminder`, `ReminderSettings`; `Invoice::recordPayment()`,
      `reversePayment()`, `derivedPaymentStatus()`, `markReminded()`; XML mapping, metadata listener, `ImmutabilityGuard`.
- [x] T2 Store: payments by id / key / invoice, reminder candidates, reminders; actor export and erasure.
- [x] T3 Services: `InvoicePaymentService` (record, markPaid, void, list, payLink, recordFromGateway; lock then
      re-read; idempotency with the unique-key backstop), `InvoiceReminderService` (dueFor, send: claim, mail, record),
      `PayLinks`, `MailTokens`, `PaymentRules`, `SystemCaller`; DI and `payments.*`.
- [x] T4 Console: `nowo:invoice-kit:reminders:send`.
- [x] T5 UI: payments section and actions on the invoice page, record / refund, mark as paid, void, reminder settings;
      7 locales; UiKit / FormKit forms only.
- [x] T6 Pay link port in the send and reminder e-mails and on the page (D3).
- [x] T7 Tests: unit (model, rules, race branches), Database flows (payments, reminders, command), `PaymentRaceTest`,
      UI pages.
- [x] T8 Docs: CONTRACT §9c and tables, CONCURRENCY, UPGRADING "To 0.5.0" (DDL per platform), CHANGELOG.
- [x] T9 Audit ZPR (PR #31 @ 5f80947): gateway redelivery on another day replays (date out of the gateway hash, event
      date parameter); keys unique per tenant and origin, UI keys `ui-` + 32 hex; best-effort card detection
      (separators, windows, prefixes, IBANs left out); `refundFromGateway()` and the webhook refusal table; reminder
      windows filtered in SQL; stuck pending reminders reported; payments in the customer export and the reference
      redaction; exact actor columns; no payment before the issue date; `InvoicePaid` on the void of a refund and the EUR
      basis documented; step 0 counted in M.
- [x] T10 Audit ZPR-v (2d88b52): the card check tests only the whole joined run (13 – 19 digits, prefix + Luhn; Maestro
      13 – 19), with a false-positive regression test; IBAN blanking only for listed countries at the start of a word
      with the exact length; stuck reminders counted with COUNT() over the last 7 days; `INPUT_001` `reference` /
      `paid_on` in the webhook table (no silent date clamp); reminder candidates filtered on the owing payment statuses.
      CI TZ=Europe/Madrid: payment and reminder DATE columns read back by their stored date (not shifted to UTC from PHP's
      zone), with a unit test of a Madrid-midnight hydration.
- [ ] Follow-up (ZPR-7): the retention redaction command (a later release) must call `InvoicePayment::redactReference()`
      with the customer snapshot redaction.
