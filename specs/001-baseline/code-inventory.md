# Code inventory — traceability

**Baseline spec**: [`spec.md`](spec.md)  
**Contract**: [`docs/CONTRACT.md`](../../docs/CONTRACT.md) (section numbers `§n` below)  
**Package**: `nowo-tech/invoice-kit-bundle`  
**Last audited**: 2026-12-13 (0.2.0 in progress, after 0.1.4)  
**Status**: Implemented

Every production file under `src/` is listed once. The responsibility column is the file's own class summary,
reviewed against the contract; a new file in `src/` must be added here in the same PR (constitution principle III).

## Table of contents

- [Bundle class](#bundle-class)
- [Domain — value objects](#domain--value-objects)
- [Domain — enums](#domain--enums)
- [Domain — model (entities)](#domain--model-entities)
- [Domain — read models](#domain--read-models)
- [Domain — events](#domain--events)
- [Domain — exceptions](#domain--exceptions)
- [Domain — numbering](#domain--numbering)
- [Domain — tax engine](#domain--tax-engine)
- [Domain — host ports](#domain--host-ports)
- [Application — services and support](#application--services-and-support)
- [API operations](#api-operations)
- [Bridges](#bridges)
- [Infrastructure — Doctrine and crypto](#infrastructure--doctrine-and-crypto)
- [Infrastructure — Symfony edge (controllers, forms, routing, API, commands, DI, ports)](#infrastructure--symfony-edge-controllers-forms-routing-api-commands-di-ports)
- [Resources — mapping, views, translations](#resources--mapping-views-translations)
- [Coverage summary](#coverage-summary)

## Bundle class

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `NowoInvoiceKitBundle.php` | Tenant-aware invoicing (contract docs/CONTRACT.md). | FR-001, §17 | Mapped |

## Domain — value objects

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Domain/Value/ActorProfile.php` | A person shown on the kit's pages (who created or issued an invoice): the actor id and a display name. | §4 | Mapped |
| `Domain/Value/ActorRef.php` | An opaque actor id of the host (the person or token acting), with the rules of {@see TenantRef}. | §4 | Mapped |
| `Domain/Value/AuditEntry.php` | One audit entry (FR-015): tenant, actor, action key (`invoice.*`), the invoice id and number, the channel and only counts, codes and field names in `$data` — never lin… | §4 | Mapped |
| `Domain/Value/CallOrigin.php` | Where a call came from: the channel (`web`, `api`, `mcp`, `console`) and, through the API, the token id and name (audited, never a secret). | §4 | Mapped |
| `Domain/Value/Currency.php` | An ISO 4217 currency and its minor-unit exponent, from a bundled table (`Currency::of('JPY')->exponent === 0`). | §4 | Mapped |
| `Domain/Value/CustomerOption.php` | One search result of the host's customer port: the reference, a label and an optional hint (tax id, city). | §4 | Mapped |
| `Domain/Value/CustomerRef.php` | A reference to a customer record of the host (`crm.company:…`, `crm.contact:…`); the snapshot is what the invoice keeps. | §4 | Mapped |
| `Domain/Value/CustomerSnapshot.php` | The customer data copied onto an invoice (typed on the draft or given by the host's customer port; frozen at issue; redacted after the retention period): legal name, t… | §4 | Mapped |
| `Domain/Value/DateImmutable.php` | A calendar date (`Y-m-d`) without time or zone (issue, operation and due dates in the tenant's zone). | §4 | Mapped |
| `Domain/Value/Decimal.php` | Parsing and printing of fixed-point decimals stored as integers (no float): `"1.5"` with scale 4 ⇒ `15000`. | §4 | Mapped |
| `Domain/Value/DocumentHash.php` | A SHA-256 digest, lower-case hexadecimal (64 characters). | §4 | Mapped |
| `Domain/Value/ExchangeRate.php` | Units of a currency per euro on a date (Q-IK-11 / Q-IK-12), stored as an integer with six decimals (`e6`): 1.0842 USD per EUR ⇒ `1084200`. | §4 | Mapped |
| `Domain/Value/Iban.php` | An IBAN, normalised (upper case, no spaces), checked with the mod-97 rule and the country's length. | §4 | Mapped |
| `Domain/Value/InvoiceBrand.php` | The brand printed on a tenant's documents: a name, an optional logo `data:` URI (PNG or JPEG checked by magic bytes, ≤ 512 KiB; SVG refused; the closed PDF runner load… | §4 | Mapped |
| `Domain/Value/InvoiceId.php` | The id of an invoice (or of a line, a delivery): a canonical lower-case UUID string (the kit makes UUIDv7). | §4 | Mapped |
| `Domain/Value/InvoiceNumber.php` | An allocated invoice number: the rendered number (≤ 60 of `A-Za-z0-9/._-`), the series key, the period key (the counter's scope, the format rendered with `#` for the c… | §4 | Mapped |
| `Domain/Value/InvoiceOutgoingMail.php` | An invoice e-mail for the host's mail sender (FR-012): tenant, invoice id and number, recipients, subject and plain body (tokens already replaced), locale, the stored … | §4 | Mapped |
| `Domain/Value/InvoiceSentMailRef.php` | What the host's mail sender answers once the e-mail is handed over: an optional message reference (≤ 128). | §4 | Mapped |
| `Domain/Value/InvoiceSeries.php` | A numbering series of a tenant for one document type (contract §4, §9; D-20261129-24): a key (1 – 32 of `a-z0-9_-`, letter first), a label (one line of 1 – 100 charact… | §4 | Mapped |
| `Domain/Value/IssuerProfile.php` | The issuer data of a tenant (contract §4, FR-002). | §4 | Mapped |
| `Domain/Value/Money.php` | An amount in integer minor units of a currency; no float anywhere. | §4 | Mapped |
| `Domain/Value/Percent.php` | A percentage in ten-thousandths of a percent (`e4`): 21 % = `210000`, 5.2 % = `52000`, 0.5 % = `5000`; 0 – 100 %. | §4 | Mapped |
| `Domain/Value/PostalAddress.php` | A postal address: up to two lines (≤ 200), postal code (≤ 20), city (≤ 100), region (≤ 100) and the country (ISO 3166-1 alpha-2, required). | §4 | Mapped |
| `Domain/Value/Quantity.php` | A line quantity in ten-thousandths (`e4`, Q-IK-7): `1.5` ⇒ `15000`. | §4 | Mapped |
| `Domain/Value/RecipientOption.php` | A suggested recipient of an invoice e-mail (the host's billing contacts of a customer). | §4 | Mapped |
| `Domain/Value/RenderedPdf.php` | The bytes of a rendered PDF (starting with `%PDF-`, at most 10 MiB) and their SHA-256, computed on construction. | §4 | Mapped |
| `Domain/Value/SecretContext.php` | What a sealed secret is bound to: the tenant and a purpose (`issuer.iban`), so a sealed value moved to another tenant's row or column cannot be opened. | §4 | Mapped |
| `Domain/Value/SourceDocument.php` | A source document the host can invoice (an accepted quote, a won deal): its reference, the customer reference, the currency, a label and link for the pages, its lines … | §4 | Mapped |
| `Domain/Value/SourceLine.php` | One line of a source document as the host gives it (copied onto the draft, then editable): description, quantity (e4), unit price (minor units), discount (percent e4 o… | §4 | Mapped |
| `Domain/Value/SourceRef.php` | A reference to a source document of the host (`crm.quote:…`, `crm.deal:…`), handled by the tagged source provider of its type. | §4 | Mapped |
| `Domain/Value/TaxId.php` | A tax id as typed (≤ 32 characters), its comparison key (upper case, without spaces, dots or dashes), its country (ISO 3166-1 alpha-2, optional) and its kind. | §4 | Mapped |
| `Domain/Value/TaxIdCheck.php` | The answer of the tax id validator: valid or not, the recognised tax id (kind and country) and a reason key when invalid (`error.tax_id_checksum`, `error.tax_id_format`). | §4 | Mapped |
| `Domain/Value/TaxRateOption.php` | One VAT rate of a country's catalogue: the rate (e4), its recargo de equivalencia rate (e4, block B) and a label key. | §4 | Mapped |
| `Domain/Value/TenantRef.php` | An opaque tenant id of the host (contract §4): 1 to 128 bytes of UTF-8, no control or format characters, no whitespace at either end, never trimmed or folded, compared… | §4 | Mapped |
| `Domain/Value/Text.php` | Text rules shared by the value objects: valid UTF-8, a maximum length in characters, no control characters (one line), or no control characters but line breaks and tab… | §4 | Mapped |
| `Domain/Value/TypedRef.php` | Shared rules of {@see CustomerRef} and {@see SourceRef}: a type (`^[a-z][a-z0-9_.-]{0,63}$`) and an opaque id (the rules of {@see TenantRef}), written `type:id`. | §4 | Mapped |

## Domain — enums

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Domain/Enum/CustomerKind.php` | Business or consumer customer. | §4, §8 | Mapped |
| `Domain/Enum/DeliveryStatus.php` | Delivery dimension of an invoice: not sent, or sent (each send is recorded; a re-send keeps sent). | §4, §8 | Mapped |
| `Domain/Enum/DocumentType.php` | Document types (contract §4). | §4, §8 | Mapped |
| `Domain/Enum/ExemptionCode.php` | Exemption causes of an exempt line (E1 art. | §4, §8 | Mapped |
| `Domain/Enum/InvoiceAction.php` | Actions on an invoice, allowed or not by its lifecycle ({@see Lifecycle::allows()}): services refuse, pages hide the button, the API answers 409 INV_002. | §4, §8 | Mapped |
| `Domain/Enum/InvoicePermission.php` | Permissions the host maps to its own keys (for example crm.invoices.view / .issue / .manage and crm.amounts.view). | §4, §8 | Mapped |
| `Domain/Enum/Lifecycle.php` | Lifecycle of an invoice (contract §8). | §4, §8 | Mapped |
| `Domain/Enum/PaymentStatus.php` | Payment dimension of an invoice (payments are block D; block A keeps unpaid with the outstanding amount). | §4, §8 | Mapped |
| `Domain/Enum/PdfStatus.php` | The stored document of an invoice: none (draft), pending (issued, not stored yet), stored, failed (retried by the render command), removed (deleted after the retention… | §4, §8 | Mapped |
| `Domain/Enum/RenderMode.php` | How a document is rendered: final (stored once at issue) or draft (DRAFT watermark, never stored). | §4, §8 | Mapped |
| `Domain/Enum/SupplyKind.php` | Goods or services (Q-IK-14): the export and reverse-charge mentions and codes differ. | §4, §8 | Mapped |
| `Domain/Enum/TaxCategory.php` | Tax category of a line: standard VAT, exempt (needs an exemption code and reason), not subject, reverse charge (block B). | §4, §8 | Mapped |
| `Domain/Enum/TaxIdKind.php` | Kinds of tax ids the validator recognises. | §4, §8 | Mapped |
| `Domain/Enum/TaxScenario.php` | Tax scenario of an invoice, from the issuer and customer countries (block A: domestic and export; intra-EU B2B with a valid VIES result is block B, until then such a c… | §4, §8 | Mapped |
| `Domain/Enum/VerifactuStatus.php` | VeriFactu record status (block C); block A keeps off. | §4, §8 | Mapped |

## Domain — model (entities)

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Domain/Model/IdempotencyRecord.php` | A stored API write outcome (table `<prefix>invoice_idempotency`, REQ-RUNTIME-003 rule 7): per tenant, key and operation, the request hash and the JSON response, kept 2… | §7, §11 | Mapped |
| `Domain/Model/Invoice.php` | The invoice aggregate root (table `<prefix>invoice`, contract §7 / §8 / §11). | §7, §11 | Mapped |
| `Domain/Model/InvoiceDelivery.php` | One send of an invoice (table `<prefix>invoice_delivery`, FR-012): when, to whom, by whom and the mail reference. | §7, §11 | Mapped |
| `Domain/Model/InvoiceLine.php` | One line of an invoice (table `<prefix>invoice_line`): written as a set while the invoice is a draft, frozen with it at issue (the persistence guard refuses any change… | §7, §11 | Mapped |
| `Domain/Model/InvoiceSettings.php` | Per-tenant invoicing settings (table `<prefix>invoice_settings`): retention years (≥ 4, default 6) and the e-mail template (subject and body with the tokens `{number}`… | §7, §11 | Mapped |
| `Domain/Model/InvoiceTaxGroup.php` | One frozen tax group of an issued invoice (table `<prefix>invoice_tax_group`; the VeriFactu breakdown): inserted in the issue unit, never changed. | §7, §11 | Mapped |
| `Domain/Model/IssuerRecord.php` | The kit's stored issuer of a tenant (table `<prefix>invoice_issuer`, `issuer.storage: kit`, Q-IK-4): plain columns, the IBAN sealed by the secret box (with its last fo… | §7, §11 | Mapped |
| `Domain/Model/Sequence.php` | A numbering counter (table `<prefix>invoice_sequence`, Q-IK-2): one row per tenant, document type, series and period key (the format rendered with `#` for the counter). | §7, §11 | Mapped |
| `Domain/Model/StoredDocument.php` | The stored PDF of an issued invoice (table `<prefix>invoice_document`, the default document store, Q-IK-19): insert-only, with its lowercase SHA-256. | §7, §11 | Mapped |

## Domain — read models

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Domain/Read/CustomerInvoiceSummary.php` | The invoices of one customer for a 360° panel: counts per lifecycle, delivery and payment status and overdue (with `view`), and the totals and outstanding per currency… | §6, §15a | Mapped |
| `Domain/Read/DeliveryOutcome.php` | The outcome of a send: the invoice, its number, the number of recipients and the mail sender's reference. | §6, §15a | Mapped |
| `Domain/Read/DeliveryView.php` | One recorded send of an invoice. | §6, §15a | Mapped |
| `Domain/Read/InvoiceDetail.php` | One invoice page (contract §6, ≤ 12 queries): the row, the lines, the tax groups (frozen on an issued invoice, computed on a draft), the customer snapshot and referenc… | §6, §15a | Mapped |
| `Domain/Read/InvoiceDocument.php` | The only input of the document renderer (contract §14): the frozen issuer and customer blocks, number (null on a draft preview), series label, dates, lines, tax groups… | §6, §15a | Mapped |
| `Domain/Read/InvoiceDocumentGroup.php` | One tax group as printed (formatted amounts; EUR counter-values for a non-euro invoice). | §6, §15a | Mapped |
| `Domain/Read/InvoiceDocumentLine.php` | One line as printed on the document: description, SKU, quantity and amounts already formatted with the invoice's currency exponent, the VAT rate and the exemption ment… | §6, §15a | Mapped |
| `Domain/Read/InvoiceFilter.php` | The one invoice filter shared by the list, the totals by series and the exports (D-20261129-24): document types, status dimensions, customer, series keys (several; his… | §6, §15a | Mapped |
| `Domain/Read/InvoiceLineView.php` | One line of an invoice page (minor units, e4 quantities and rates). | §6, §15a | Mapped |
| `Domain/Read/InvoiceListQuery.php` | The invoice list (FR-013): the shared {@see InvoiceFilter}, server sort, page and rows per page. | §6, §15a | Mapped |
| `Domain/Read/InvoiceListResult.php` | One page of the invoice list. | §6, §15a | Mapped |
| `Domain/Read/InvoiceSeriesTotals.php` | The totals of one series (D-20261129-24): its key, its label (the current catalogue label, else the label snapshot of its latest document), the document count and the … | §6, §15a | Mapped |
| `Domain/Read/InvoiceSettingsView.php` | The settings page (contract §6): the settings and their version, and the issuer (its masked IBAN, its version, its missing fields) and whether the kit stores it (`kit`… | §6, §15a | Mapped |
| `Domain/Read/InvoiceView.php` | One invoice as a list row (contract §6): status dimensions, number, series key and label snapshot, dates, customer name, currency and totals (minor units), derived ove… | §6, §15a | Mapped |
| `Domain/Read/IssueOutcome.php` | The outcome of an issue (contract §6): the number, the new version, the document status after the render (stored, or failed / pending to be retried), the VeriFactu sta… | §6, §15a | Mapped |
| `Domain/Read/IssuedInvoiceRecord.php` | An invoice as it is frozen inside the issue unit (contract §9 step 7), the input of the issue participant: tenant, id, type, number, dates, the issuer snapshot fields … | §6, §15a | Mapped |
| `Domain/Read/SeriesCurrencyTotals.php` | The totals of one series in one currency (minor units): count, net, tax, recargo and withholding (block B) and total. | §6, §15a | Mapped |
| `Domain/Read/SeriesOption.php` | A series in the draft's picker (FR-004): the series, whether it is the default and the preview of its next number (approximate: read without a lock, not reserved). | §6, §15a | Mapped |
| `Domain/Read/SeriesUsage.php` | A series key that has documents (archived ones included, D-20261129-24), with its label (the current catalogue label, else the latest snapshot) and whether the catalog… | §6, §15a | Mapped |
| `Domain/Read/SourceLedgerView.php` | What a source has been invoiced (FR-005, the "Invoiced: x %" box): the source's total, the total of its issued invoices and of its drafts in the source's currency, the… | §6, §15a | Mapped |
| `Domain/Read/StoredPdf.php` | The stored PDF of an issued invoice, its hash re-checked: bytes, hash and a safe file name (`<number>.pdf` with the number's characters only). | §6, §15a | Mapped |

## Domain — events

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Domain/Event/InvoiceDocumentStored.php` | The PDF of an issued invoice was stored (its SHA-256). | §18, FR-015 | Mapped |
| `Domain/Event/InvoiceDraftCreated.php` | A draft was created (blank or from a source). | §18, FR-015 | Mapped |
| `Domain/Event/InvoiceDraftDeleted.php` | A draft was deleted (hard delete; drafts have no number, so no gap). | §18, FR-015 | Mapped |
| `Domain/Event/InvoiceEvent.php` | Base of the kit's events (contract §19): dispatched after the commit, ids and value objects only (REQ-ARCH-001); a rolled-back or replayed unit dispatches nothing. | §18, FR-015 | Mapped |
| `Domain/Event/InvoiceIssued.php` | An invoice was issued: its number, type, source and customer references. | §18, FR-015 | Mapped |
| `Domain/Event/InvoiceSent.php` | An invoice was handed to the mail sender (the number of recipients only). | §18, FR-015 | Mapped |

## Domain — exceptions

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Domain/Exception/AccessDeniedException.php` | A permission the caller does not hold in the tenant (answered with `security.deny_status`, 404 by default, Q-IK-20; API `ACCESS_002`). | §15 codes | Mapped |
| `Domain/Exception/AmountOverflowException.php` | An amount or an intermediate product of the tax engine beyond the 64-bit integer range (answered as the invalid input `error.total_too_large`). | §15 codes | Mapped |
| `Domain/Exception/ConflictException.php` | A domain conflict (409 with its own body code and no `X-Conflict-Code`): a stale version, an action the state does not allow, a number taken by another scope, a docume… | §15 codes | Mapped |
| `Domain/Exception/DocumentTamperedException.php` | The stored PDF no longer matches the hash recorded at issue (500; the bytes are never served, a critical log and an `invoice.document_tampered` audit entry are written). | §15 codes | Mapped |
| `Domain/Exception/InvalidInputException.php` | Invalid input (422): field → translation key of the problem (`lines.2.quantity` → `error.quantity`). | §15 codes | Mapped |
| `Domain/Exception/InvoiceLockedException.php` | A fiscal mutator called on an issued invoice (contract §11; mapped to 409 `INV_002`): issued invoices are immutable. | §15 codes | Mapped |
| `Domain/Exception/IssuerIncompleteException.php` | Issuing refused while the issuer data is incomplete (422 `INV_003`, FR-002) with the list of missing fields. | §15 codes | Mapped |
| `Domain/Exception/NotAvailableException.php` | Nothing to show (404, API `ACCESS_001`): no tenant, the feature gate off, no actor, a missing invoice or another tenant's. | §15 codes | Mapped |
| `Domain/Exception/RateLimitedException.php` | A rate limit of `rate_limits.*` refused the call (429 + `Retry-After`, API `RATE_001`): send, preview, issue, PDF, API. | §15 codes | Mapped |
| `Domain/Exception/UnavailableException.php` | A collaborator the action needs is not installed or failed (503): sending without a mail sender or a failed hand-over (`INV_009`). | §15 codes | Mapped |

## Domain — numbering

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Domain/Numbering/NumberFormat.php` | Invoice number formats (contract §9, the rules of the house quote numbering): tokens `{YYYY}`, `{YY}`, `{MM}` (of the issue date in the tenant's zone), `{SERIES}` (the… | §9, FR-004 | Mapped |

## Domain — tax engine

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Domain/Tax/BuiltInTaxIdValidator.php` | The bundled tax id validator (FR-003; pure, a host's shared validator may delegate to it): Spanish NIF / NIE / CIF with their control characters, EU VAT numbers by the… | §12, FR-003, FR-007, FR-010 | Mapped |
| `Domain/Tax/BundledTaxRateCatalogue.php` | The bundled rate catalogue (FR-010): Spain's VAT 21 / 10 / 4 / 0 % with their recargo de equivalencia rates 5.2 / 1.4 / 0.5 / 0 % (block B uses them); no catalogue els… | §12, FR-003, FR-007, FR-010 | Mapped |
| `Domain/Tax/InvoiceTotals.php` | The totals of an invoice (minor units): each line's rounded base, the tax groups, net (Σ bases), tax, recargo, withholding and total = net + tax + recargo − withholdin… | §12, FR-003, FR-007, FR-010 | Mapped |
| `Domain/Tax/InvoiceTotalsCalculator.php` | The one pure totals calculator (contract §12, FR-007), integer minor units only: - line base = round(qty × price × (1 − pct)) with a percent discount, round(qty × pric… | §12, FR-003, FR-007, FR-010 | Mapped |
| `Domain/Tax/LineInput.php` | One line as the calculator sees it: quantity (e4), unit price (minor units), discount (percent e4 or amount, never both), tax category, VAT and recargo rates (e4), exe… | §12, FR-003, FR-007, FR-010 | Mapped |
| `Domain/Tax/Rounding.php` | Exact integer arithmetic of the tax engine (contract §12): `round(a × b / d)` with rounding half away from zero (Q-IK-6, "half up" on the magnitude, so negated inputs … | §12, FR-003, FR-007, FR-010 | Mapped |
| `Domain/Tax/TaxGroupTotal.php` | One tax group of an invoice (the VeriFactu breakdown): its key, category, rates, exemption code, the sum of the line bases and the tax and recargo rounded once on that… | §12, FR-003, FR-007, FR-010 | Mapped |
| `Domain/Tax/TaxRuleResolver.php` | The tax scenario of an invoice and its effect on the lines (contract §12; block A): - **Domestic**: the issuer and the customer in the same country, or a customer in a… | §12, FR-003, FR-007, FR-010 | Mapped |

## Domain — host ports

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Domain/Port/InvoiceAccessCheckerInterface.php` | The permission decisions of the current caller in a tenant (contract §15): the host maps the kit's permissions to its own keys (for example `crm.invoices.view` / `.iss… | §5 | Mapped |
| `Domain/Port/InvoiceActorDirectoryInterface.php` | Display names of actors on the kit's pages (who created / issued). | §5 | Mapped |
| `Domain/Port/InvoiceActorResolverInterface.php` | The acting person of the current call (default: the signed-in user's identifier). | §5 | Mapped |
| `Domain/Port/InvoiceAuditSinkInterface.php` | Where audit entries go (FR-015): a PSR log line by default; a host sink (the CRM's audit) through `audit.sink`. | §5 | Mapped |
| `Domain/Port/InvoiceBrandProviderInterface.php` | The brand of a tenant's documents and e-mails (default: the kit's neutral brand; the issuer's logo, when set, overrides the brand logo on the PDF). | §5 | Mapped |
| `Domain/Port/InvoiceCustomerProviderInterface.php` | The host's customer records (optional, Q-IK-5): none by default (the customer is typed on the draft). | §5 | Mapped |
| `Domain/Port/InvoiceDocumentRendererInterface.php` | Renders an invoice into a PDF (FR-011): the ReportKit bridge when installed; none ⇒ issuing still works and the document stays `failed` until a renderer exists. | §5 | Mapped |
| `Domain/Port/InvoiceDocumentStoreInterface.php` | Where the issued PDFs live (Q-IK-19): a database blob by default (`<prefix>invoice_document`, insert-only). | §5 | Mapped |
| `Domain/Port/InvoiceExchangeRateProviderInterface.php` | Exchange rates per euro (Q-IK-12): the host's adapter (the ECB rate of the date, the previous business day when the date has none). | §5 | Mapped |
| `Domain/Port/InvoiceFeatureGateInterface.php` | Whether invoicing is on for a tenant (FR-001; default `feature.default_enabled`, false). | §5 | Mapped |
| `Domain/Port/InvoiceIssueParticipantInterface.php` | A participant of the issue unit (contract §9 step 7): called inside unit 1, after the number is drawn and the invoice frozen, **on the same connection and inside the s… | §5 | Mapped |
| `Domain/Port/InvoiceIssuerProviderInterface.php` | The issuer data of a tenant (contract §5.1, Q-IK-4). | §5 | Mapped |
| `Domain/Port/InvoiceMailSenderInterface.php` | Sends an invoice e-mail (FR-012): the host picks the sending address (a verified domain of the tenant, or its own sender with the tenant's name and Reply-To). | §5 | Mapped |
| `Domain/Port/InvoiceSecretBoxInterface.php` | Seals secrets at rest (the issuer IBAN in the kit's storage; block C certificates), bound to their context (tenant + purpose). | §5 | Mapped |
| `Domain/Port/InvoiceSeriesProviderInterface.php` | The series catalogue of a tenant per document type (contract §5.1, Q-IK-2). | §5 | Mapped |
| `Domain/Port/InvoiceSourceProviderInterface.php` | A source of invoice drafts (tagged `nowo_invoice_kit.source`, autoconfigured): an accepted quote, a won deal. | §5 | Mapped |
| `Domain/Port/InvoiceTaxIdValidatorInterface.php` | Tax id validation (FR-003; the same validator serves issuer and customer). | §5 | Mapped |
| `Domain/Port/InvoiceTaxRateCatalogueInterface.php` | The VAT rates of a country on a date (FR-010). | §5 | Mapped |
| `Domain/Port/InvoiceTenantResolverInterface.php` | The tenant of the current call (contract §5.1; default: the single tenant `default`). | §5 | Mapped |

## Application — services and support

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Application/Access/InvoiceCallerInterface.php` | Who is calling, for ONE call: the tenant, the actor, the permission decisions and the origin. | §6, §9, §10, §19 | Mapped |
| `Application/Access/SessionCaller.php` | The caller of the pages and the public services: the host's tenant resolver, actor resolver and access checker, asked on every call. | §6, §9, §10, §19 | Mapped |
| `Application/DeliveryService.php` | Sends an issued invoice (FR-012, contract §10): a claim unit locks the invoice, checks the state and the stored PDF (its hash re-checked) and builds the e-mail (the te… | §6, §9, §10, §19 | Mapped |
| `Application/DeliveryServiceInterface.php` | Sends an issued invoice (FR-012): needs the stored PDF; the e-mail goes out after a claim unit, the delivery is recorded in a second unit only when the mail sender acc… | §6, §9, §10, §19 | Mapped |
| `Application/DocumentService.php` | The stored PDF of an issued invoice (contract §9 "render" and unit 2, §13): renders the frozen invoice outside every transaction, then stores it in its own unit under … | §6, §9, §10, §19 | Mapped |
| `Application/Input/DraftInput.php` | A draft's fields (create and update; contract §6). | §6, §9, §10, §19 | Mapped |
| `Application/Input/DraftLineInput.php` | One draft line as typed (validated by the draft service, problems keyed `lines.<n>.<field>`): description, quantity (e4), unit price (minor units), discount (percent e… | §6, §9, §10, §19 | Mapped |
| `Application/Input/IssueOptions.php` | Options of an issue (contract §6): confirm invoicing more than the source (Q-IK-22, audited). | §6, §9, §10, §19 | Mapped |
| `Application/Input/IssuerInput.php` | The issuer data for the kit's storage. | §6, §9, §10, §19 | Mapped |
| `Application/Input/SendInput.php` | A send (FR-012): 1 to 10 recipients, and optionally the subject and body (else the tenant's template, else the kit's translated default) and the e-mail locale. | §6, §9, §10, §19 | Mapped |
| `Application/Input/SettingsInput.php` | The tenant's settings (retention years ≥ `retention.min_years`, the e-mail template). | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceAccess.php` | Resolves every call (contract §6, §14): tenant → feature gate → actor → permissions, per call. | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceContext.php` | The tenant, actor, "now", the tenant's zone and the caller of one call, resolved by {@see InvoiceAccess}. | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceDraftService.php` | Drafts (contract §6, FR-005 / FR-006): every write is one unit; the draft is locked `FOR UPDATE` and its version compared before an edit or a delete; lines are replace… | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceDraftServiceInterface.php` | Drafts (contract §6): create blank or from a source, update (optimistic version), delete, preview the next number and the DRAFT PDF. | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceIssuerService.php` | Issues a draft (contract §9, Q-IK-3). | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceIssuerServiceInterface.php` | Issues a draft (contract §9, Q-IK-3). | §6, §9, §10, §19 | Mapped |
| `Application/InvoicePersonalData.php` | GDPR export and erasure (FR-016, contract §19) for the host's own flows. | §6, §9, §10, §19 | Mapped |
| `Application/InvoicePersonalDataInterface.php` | GDPR (FR-016, contract §19), for the host's export and erasure flows (no permission check: the host decides who may run them). | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceReader.php` | Reads (contract §6): every call needs `view` and `amounts_view`. | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceReaderInterface.php` | Reads (contract §6): every call needs `view` and `amounts_view` (an invoice is all amounts, FR-014), except {@see self::counts()} (counts with `view`, amounts with `am… | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceSettingsService.php` | The tenant's settings and the kit-stored issuer (contract §6; `manage` alone, 0.3.0+: nothing here is an amount): upserts under the row lock with the version compared (409 `INV_012`); the iss… | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceSettingsServiceInterface.php` | The tenant's settings and the kit-stored issuer (`manage` alone since 0.3.0: the settings carry no amount). | §6, §9, §10, §19 | Mapped |
| `Application/InvoiceTotalsBySeriesInterface.php` | Totals grouped by series (D-20261129-24): the same {@see InvoiceFilter} as the list (drafts excluded when it names no lifecycle), one grouped query, `view` + `amounts_… | §6, §9, §10, §19 | Mapped |
| `Application/Port/DuplicateRowException.php` | A unique key refused a row: another writer stored the same number, settings row or idempotency key first. | §6, §9, §10, §19 | Mapped |
| `Application/Port/IdGeneratorInterface.php` | Makes the ids of new rows (canonical lower-case UUIDv7; Symfony Uid in Infrastructure). | §6, §9, §10, §19 | Mapped |
| `Application/Port/InvoiceRateLimiterInterface.php` | The rate limits of `rate_limits.*` (send, preview, issue, pdf, api), keyed per tenant and actor (the API: per token). | §6, §9, §10, §19 | Mapped |
| `Application/Port/InvoiceStoreInterface.php` | The kit's persistence (Doctrine in Infrastructure). | §6, §9, §10, §19 | Mapped |
| `Application/Port/InvoiceTextsInterface.php` | The kit's translated texts (domain `NowoInvoiceKitBundle`) in a given locale: legal mentions frozen at issue, the default e-mail subject and body. | §6, §9, §10, §19 | Mapped |
| `Application/Port/TransactionRunnerInterface.php` | Runs the kit's units of work on its entity manager (contract §10): `write()` is a transaction-doctrine write unit (replayed after a deadlock or a lock-wait timeout; 40… | §6, §9, §10, §19 | Mapped |
| `Application/Support/DocumentBuilder.php` | Builds the renderer's input from an invoice (contract §13): amounts formatted with the currency's exponent, rates and quantities as decimals, the legal mentions one pe… | §6, §9, §10, §19 | Mapped |
| `Application/Support/Effects.php` | The side effects of one call (contract §18): events and audit entries collected inside the write unit and released only after its commit. | §6, §9, §10, §19 | Mapped |
| `Application/Support/IssuerSnapshot.php` | The issuer profile as plain fields (the snapshot frozen on an issued invoice, and the kit's issuer storage) and back. | §6, §9, §10, §19 | Mapped |
| `Application/Support/KitSupport.php` | The collaborators every service shares: access, store, runner, ids, audit sink and event dispatcher, and the write unit with its after-commit effects. | §6, §9, §10, §19 | Mapped |
| `Application/Support/LineRules.php` | The rules of draft lines (FR-006, FR-010): every problem keyed `lines.<n>.<field>` (n from 0): a one-line description, a positive quantity, a unit price within ±10^13 … | §6, §9, §10, §19 | Mapped |
| `Application/Support/Pricing.php` | The totals of a set of lines for an issuer country, a customer address, a currency and an optional exchange rate: the scenario's rules applied to each line, the pure c… | §6, §9, §10, §19 | Mapped |
| `Application/Support/SeriesCatalogue.php` | The tenant's series of a type, asked on every call (contract §9): the host's catalogue, else the kit's default series of the type; series of another type or with an in… | §6, §9, §10, §19 | Mapped |

## API operations

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Api/ApiCaller.php` | The caller of ONE API call (contract §15): the call's tenant and the principal's actor, the host's permission decisions, the origin (channel and token, audited). | §15 | Mapped |
| `Api/ApiInput.php` | Strict parsing of the API's parameters and bodies (contract §15): unknown keys, wrong types and values out of their rule are refused as `INPUT_001` with field keys (`l… | §15 | Mapped |
| `Api/ApiPresenter.php` | The JSON shapes of the API (docs/API.md): amounts in minor units with `currency` and `exponent`, quantities and rates as e4 integers, instants in ATOM, untrusted text … | §15 | Mapped |
| `Api/InvoiceApiCall.php` | One call of the operations layer: the operation, the principal, the tenant (the host's tenant of the request or of the agent session), the path / query parameters (`id… | §15 | Mapped |
| `Api/InvoiceApiCode.php` | The API error codes (`^[A-Z][A-Z0-9]*_[0-9]{3}$`, contract §15); messages are static English without ids, names or amounts. | §15 | Mapped |
| `Api/InvoiceApiGrant.php` | What a token may do (contract §15): a level and the ticks `amounts` (required by every operation, an invoice is all amounts), `destructive` (draft deletion) and `fisca… | §15 | Mapped |
| `Api/InvoiceApiLevel.php` | The level of an API grant (contract §15): `view` ⊂ `issue` ⊂ `manage`. | §15 | Mapped |
| `Api/InvoiceApiOperation.php` | The operations of `/invoicing/v1` and their agent tools (contract §15; catalogue `tests/Contract/invoicing-api-v1.json`). | §15 | Mapped |
| `Api/InvoiceApiOperations.php` | The operations layer (contract §15, docs/API.md): checks the call in the documented order (reach, feature gate, grant, person, rate limit, write headers, idempotency r… | §15 | Mapped |
| `Api/InvoiceApiOperationsInterface.php` | The operations layer (contract §15; `api.enabled`): the in-process door the host's agent tools call, and what the JSON controllers wrap. | §15 | Mapped |
| `Api/InvoiceApiPrincipal.php` | Who calls the API or an agent tool (contract §15): the acting person, the grant, the reach, the token id and name (audited), the channel (`api` or `mcp`) and an opaque… | §15 | Mapped |
| `Api/InvoiceApiReach.php` | The tenants a token reaches: every tenant (but the listed exceptions) or only the listed ones (exact ids). | §15 | Mapped |
| `Api/InvoiceApiResult.php` | The answer of one call, the same shape on HTTP and for agent tools: an HTTP status, a JSON-ready body and headers. | §15 | Mapped |

## Bridges

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Bridge/DoctrineEncrypt/DoctrineEncryptInvoiceSecretBox.php` | {@see InvoiceSecretBoxInterface} on DoctrineEncrypt's encryptors (`secrets.box: DoctrineEncryptInvoiceSecretBox`, nowo-tech/doctrine-encrypt-bundle installed): the con… | §5 (renderer, secret box) | Mapped |
| `Bridge/ReportKit/ReportKitInvoiceRenderer.php` | {@see InvoiceDocumentRendererInterface} on ReportKit's closed PDF runner (`documents.report_kit: true`, ReportKit >= 0.3 installed): the kit's template `@NowoInvoiceKi… | §5 (renderer, secret box) | Mapped |

## Infrastructure — Doctrine and crypto

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Infrastructure/Crypto/SodiumSecretBox.php` | The default {@see InvoiceSecretBoxInterface}: XChaCha20-Poly1305 (libsodium) with the keys of `secrets.keys` (id => base64 32-byte key; the first one seals, every one … | §7, §10, §11 | Mapped |
| `Infrastructure/Doctrine/BinaryCollation.php` | Collation of the identifier and reference columns on MySQL / MariaDB (contract section 6.1, rule LQ): binary and NO PAD where the server has one, so `usera` is not `Us… | §7, §10, §11 | Mapped |
| `Infrastructure/Doctrine/DatabaseDocumentStore.php` | The default {@see InvoiceDocumentStoreInterface} (Q-IK-19): a database blob in `<prefix>invoice_document`, insert-only, written inside the caller's "store document" un… | §7, §10, §11 | Mapped |
| `Infrastructure/Doctrine/DoctrineInvoiceStore.php` | {@see InvoiceStoreInterface} on the kit's entity manager. | §7, §10, §11 | Mapped |
| `Infrastructure/Doctrine/DoctrineTransactionRunner.php` | The kit's units of work on its entity manager (contract §10). | §7, §10, §11 | Mapped |
| `Infrastructure/Doctrine/ImmutabilityGuard.php` | The persistence guard of issued invoices (contract §11, defence in depth behind the domain): on every flush of the kit's entity manager it refuses a change of any colu… | §7, §10, §11 | Mapped |
| `Infrastructure/Doctrine/InvoiceMetadataListener.php` | Doctrine `loadClassMetadata` listener of the kit's entities only (on a shared entity manager the host's classes are untouched): prefixes tables, indexes and unique con… | §7, §10, §11 | Mapped |
| `Infrastructure/Doctrine/Type/UtcDateTimeType.php` | Every instant of the kit is stored and read as **UTC to the microsecond**, whatever PHP's `date.timezone` is: the column is `DATETIME(6)` on MySQL / MariaDB and `TIMES… | §7, §10, §11 | Mapped |

## Infrastructure — Symfony edge (controllers, forms, routing, API, commands, DI, ports)

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Infrastructure/Symfony/Api/InvoiceApiAuthenticatorInterface.php` | Who calls the JSON API (`api.http.authenticator`): the host turns a request (a bearer token, the session) into a principal, or null (404 `ACCESS_001`). | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Api/InvoiceApiController.php` | The JSON API (`/invoicing/v1`): builds an {@see InvoiceApiCall} from the request (principal from the authenticator, tenant from the tenant resolver, route and query pa… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Api/InvoiceApiRouteLoader.php` | Route type `nowo_invoice_kit_api`: the JSON API under `<api.prefix>/invoicing/v1` (the loader adds the base, `nowo_invoice_kit.api_path`; the host imports it without a… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Api/SecurityUserInvoiceApiAuthenticator.php` | The default API authenticator: the signed-in person (the kit's actor resolver) in the request's tenant, with a grant from the access checker (level manage / issue / vi… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Command/ApiPurgeIdempotencyCommand.php` | Deletes the stored API outcomes older than `api.idempotency_hours`. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Command/DocumentsRenderCommand.php` | Retries the stored documents of issued invoices (contract §9): failed ones, and pending ones older than `documents.stale_pending_seconds` (an in-flight render is left … | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Controller/DraftForms.php` | The draft form's data and its conversion into a {@see DraftInput}: decimals typed in the currency's exponent, quantities with up to 3 decimals, rates in percent; the b… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Controller/InvoiceController.php` | The invoice pages (contract §16): list, new (blank or from a source), page, edit, DRAFT preview, issue, stored PDF, send, delete and internal notes. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Controller/SettingsController.php` | The settings page (contract §16; `manage` alone since 0.3.0, it shows no amount): the issuer of the kit's storage (the IBAN never prefilled, an empty field keeps the stored one; read-only when a ho… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Controller/UiSupport.php` | Shared helpers of the kit's pages: rendering, forms, URLs, translated flashes, the action CSRF token and the mapping of domain refusals onto forms. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/DependencyInjection/ApiServiceDefinitions.php` | The services of the API (`api.enabled`): the operations layer (public, for the host's agent tools) and, with `api.http.enabled`, the authenticator, the JSON controller… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/DependencyInjection/Compiler/InvoiceKitPass.php` | Build-time checks of an enabled kit: DoctrineBundle and NowoTransactionDoctrineBundle are registered (the write unit and the commit ledger behind `CONFLICT_002`), the … | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/DependencyInjection/Compiler/TwigNamespacePass.php` | Registers the `@NowoInvoiceKitBundle` Twig namespace (REQ-TWIG-002, 0.2.0) by moving, in place, the paths Symfony gives the derived `@NowoInvoiceKit` namespace (alias removed in 0.3.0), host overrides included. | §7, §16, REQ-TWIG-002 | Mapped |
| `Infrastructure/Symfony/DependencyInjection/ConfigurationTree.php` | The strict configuration tree of `nowo_invoice_kit` (REQ-SF-006, contract §18): unknown keys fail, every key has its documented default, number formats are validated a… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/DependencyInjection/ParameterFlattener.php` | Flattens the validated configuration into `nowo_invoice_kit.<path>` container parameters (lists and leaves kept as values; the secret keys are never published). | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/DependencyInjection/ServiceDefinitions.php` | The kit's services (only with `enabled: true`): default port adapters, persistence, the application services and their interfaces (public), the commands and the HTTP l… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/DependencyInjection/UiServiceDefinitions.php` | The services of the pages (`ui.enabled`): the two route loaders, the controllers, the form types and the UI helper. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Form/DraftLineType.php` | One draft line as typed: description, quantity (up to 3 decimals), unit price and discounts (decimals of the currency), tax category and rate (percent), exemption code… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Form/DraftType.php` | A draft (new and edit): series, customer (typed snapshot), currency and exchange rate, document locale, dates, payment terms, notes and the lines (the stored ones plus… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Form/InvoiceFilterType.php` | The invoice list filters (GET, no CSRF): text, document type, the three status dimensions, series (several, archived ones included), issue date range, currency, sort, … | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Form/IssueType.php` | Confirms an issue: the draft's version and the confirmation of invoicing more than the source (Q-IK-22). | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Form/IssuerType.php` | The kit-stored issuer: legal and trade name, tax id, address, contact, bank account (the IBAN is never prefilled; an empty field keeps the stored one), payment terms, … | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Form/NotesType.php` | The internal notes of an invoice (never printed; writable after issue) and its version. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Form/SendType.php` | Sending an invoice: recipients (comma separated, at most 10), subject and body (empty: the tenant's template, else the kit's default) and the e-mail locale. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Form/SettingsType.php` | The tenant's settings: retention years and the e-mail template (tokens {number}, {customer}, {total}, {due_date}, {issuer}), with the version. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Form/SourceType.php` | Confirms a draft made from a source document (its lines, currency and customer are copied): the series to use. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Http/DomainExceptionListener.php` | Turns the kit's domain exceptions on its own pages (routes `nowo_invoice_kit_*`) into HTTP errors the host renders with its error pages: 404 (not available), `security… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/ConfiguredFeatureGate.php` | The default feature gate: `feature.default_enabled` for every tenant (false by default, FR-001). | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/ConfiguredSeriesProvider.php` | The default series provider: one series `default` per document type on `series.defaults` (validated at compile time), labelled with the type. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/KitIssuerProvider.php` | The default issuer provider (`issuer.storage: kit`, Q-IK-4): the tenant's row of `<prefix>invoice_issuer`, the IBAN unsealed per call with the secret box (an IBAN that… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/LoggerAuditSink.php` | The default audit sink: one PSR log line per entry (info level, channel of the host's logger) with ids, codes and counts only. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/NeutralBrandProvider.php` | The default brand provider: the kit's neutral brand for every tenant. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/NullActorDirectory.php` | The default actor directory: knows nobody (the pages show actor ids). | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/RoleAccessChecker.php` | The default access checker (contract §14): a permission is granted when the signed-in user holds any role of its list (`security.access_roles` for view, `issue_roles`,… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/SecurityActorResolver.php` | The default actor resolver: the signed-in user's identifier (null without one), or `anonymous` with `security.allow_unauthenticated` (dev / demo only). | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/SingleTenantResolver.php` | The default tenant resolver: one tenant `default` in PHP's default time zone. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/SymfonyMailerSender.php` | The Symfony Mailer adapter of {@see InvoiceMailSenderInterface} (`mail.symfony_mailer.enabled`): From the configured address (with the issuer's name as display name), … | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/SymfonyRateLimiter.php` | {@see InvoiceRateLimiterInterface} on Symfony RateLimiter: one factory per bucket (the kit's sliding window on the host's cache, or a host factory of `rate_limits.<buc… | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/TranslatorTexts.php` | The kit's texts through Symfony's translator (domain `NowoInvoiceKitBundle`), in the locale asked. | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Port/UuidV7Generator.php` | Ids of new rows: canonical lower-case UUIDv7 (Symfony Uid). | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Routing/InvoiceRouteLoader.php` | Route loader `nowo_invoice_kit_ui` (contract §16): the invoice pages, imported by the host under its own prefix (`{resource: ., type: nowo_invoice_kit_ui}`). | §14, §15, §16, §17 | Mapped |
| `Infrastructure/Symfony/Routing/SettingsRouteLoader.php` | Route loader `nowo_invoice_kit_settings_ui` (contract §16): the settings page, mounted by the host where it wants (apart from the invoices); no route with `ui.settings… | §14, §15, §16, §17 | Mapped |

## Resources — mapping, views, translations

| Source file | Responsibility | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Resources/config/doctrine/IdempotencyRecord.orm.xml` | XML mapping of `IdempotencyRecord` | §7, §16, I18N | Mapped |
| `Resources/config/doctrine/Invoice.orm.xml` | XML mapping of `Invoice` | §7, §16, I18N | Mapped |
| `Resources/config/doctrine/InvoiceDelivery.orm.xml` | XML mapping of `InvoiceDelivery` | §7, §16, I18N | Mapped |
| `Resources/config/doctrine/InvoiceLine.orm.xml` | XML mapping of `InvoiceLine` | §7, §16, I18N | Mapped |
| `Resources/config/doctrine/InvoiceSettings.orm.xml` | XML mapping of `InvoiceSettings` | §7, §16, I18N | Mapped |
| `Resources/config/doctrine/InvoiceTaxGroup.orm.xml` | XML mapping of `InvoiceTaxGroup` | §7, §16, I18N | Mapped |
| `Resources/config/doctrine/IssuerRecord.orm.xml` | XML mapping of `IssuerRecord` | §7, §16, I18N | Mapped |
| `Resources/config/doctrine/Sequence.orm.xml` | XML mapping of `Sequence` | §7, §16, I18N | Mapped |
| `Resources/config/doctrine/StoredDocument.orm.xml` | XML mapping of `StoredDocument` | §7, §16, I18N | Mapped |
| `Resources/translations/NowoInvoiceKitBundle.de.yaml` | UI strings (de) | §7, §16, I18N | Mapped |
| `Resources/translations/NowoInvoiceKitBundle.en.yaml` | UI strings (en) | §7, §16, I18N | Mapped |
| `Resources/translations/NowoInvoiceKitBundle.es.yaml` | UI strings (es) | §7, §16, I18N | Mapped |
| `Resources/translations/NowoInvoiceKitBundle.fr.yaml` | UI strings (fr) | §7, §16, I18N | Mapped |
| `Resources/translations/NowoInvoiceKitBundle.it.yaml` | UI strings (it) | §7, §16, I18N | Mapped |
| `Resources/translations/NowoInvoiceKitBundle.nl.yaml` | UI strings (nl) | §7, §16, I18N | Mapped |
| `Resources/translations/NowoInvoiceKitBundle.pt.yaml` | UI strings (pt) | §7, §16, I18N | Mapped |
| `Resources/views/form.html.twig` | Twig template `form.html.twig` | §7, §16, I18N | Mapped |
| `Resources/views/invoice/show.html.twig` | Twig template `invoice/show.html.twig` | §7, §16, I18N | Mapped |
| `Resources/views/pdf/invoice.html.twig` | Twig template `pdf/invoice.html.twig` | §7, §16, I18N | Mapped |
| `Resources/views/settings.html.twig` | Twig template `settings.html.twig` | §7, §16, I18N | Mapped |

## Coverage summary

| Category | Files | Mapped |
| --- | ---: | ---: |
| Bundle class | 1 | 1 |
| Domain — value objects | 36 | 36 |
| Domain — enums | 15 | 15 |
| Domain — model (entities) | 9 | 9 |
| Domain — read models | 21 | 21 |
| Domain — events | 6 | 6 |
| Domain — exceptions | 10 | 10 |
| Domain — numbering | 1 | 1 |
| Domain — tax engine | 8 | 8 |
| Domain — host ports | 19 | 19 |
| Application — services and support | 37 | 37 |
| API operations | 13 | 13 |
| Bridges | 2 | 2 |
| Infrastructure — Doctrine and crypto | 8 | 8 |
| Infrastructure — Symfony edge (controllers, forms, routing, API, commands, DI, ports) | 42 | 42 |
| Resources — mapping, views, translations | 20 | 20 |
| **Total production sources** | **248** | **248** |

Audit command (production count): `git ls-files src | wc -l` → **248** (2026-12-13).
