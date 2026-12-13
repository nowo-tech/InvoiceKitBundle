# InvoiceKit API and agent tools

The JSON API under `<api.prefix>/invoicing/v1` and the operations layer the host's agent (MCP) tools call. Both are off
by default: `api.enabled` turns the operations layer on, `api.http.enabled` adds the JSON routes (loader
`nowo_invoice_kit_api`). Container parameters: `nowo_invoice_kit.api_prefix` (`/api`) and `nowo_invoice_kit.api_path`
(`/api/invoicing/v1`) for `security.yaml`. Operation catalogue: `tests/Contract/invoicing-api-v1.json`.

## Table of contents

- [Operations layer](#operations-layer)
- [Checks, in order](#checks-in-order)
- [Shapes](#shapes)
- [Operations](#operations)
- [Codes](#codes)

## Operations layer

```php
namespace Nowo\InvoiceKitBundle\Api;

interface InvoiceApiOperationsInterface
{
    public function run(InvoiceApiCall $call): InvoiceApiResult;   // never throws for a domain outcome
}

final readonly class InvoiceApiCall
{
    public function __construct(
        public InvoiceApiOperation $operation,      // enum: invoices.list … invoice.send, ->tool() gives invoice_*
        public InvoiceApiPrincipal $principal,
        public TenantRef $tenant,                   // the host's tenant of the request / agent session
        public array $params = [],                  // path and query: id, type, filters
        public array $body = [],                    // JSON body of writes
        public ?string $idempotencyKey = null,      // every POST
        public ?int $ifMatch = null,                // versioned writes
    );
}

final readonly class InvoiceApiPrincipal
{
    public function __construct(
        public ActorRef $actor,
        public InvoiceApiGrant $grant,              // level view|issue|manage + ticks amounts, destructive, fiscal
        public InvoiceApiReach $reach,              // everything($except) or limitedTo($tenants)
        public ?string $tokenId = null,             // audited
        public ?string $tokenName = null,
        public string $channel = 'api',             // 'api' or 'mcp'
        public ?object $hostContext = null,
    );
}

final readonly class InvoiceApiResult { public int $status; public array $body; public array $headers; }
```

The JSON controllers build the call from the request (the principal from `InvoiceApiAuthenticatorInterface`, the tenant
from the kit's tenant resolver) and write `InvoiceApiResult` as the response. A host's MCP tool builds the call itself
and returns the body.

`Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api\InvoiceApiAuthenticatorInterface::authenticate(Request):
?InvoiceApiPrincipal` (`api.http.authenticator`): default, the signed-in user. A session carries no token, so its grant
is the full one (level manage, every tick) and every tenant is in reach: step 3 below then checks the person's own
permissions and answers a missing one with `security.deny_status`, as the pages do.

The default access checker (`RoleAccessChecker`, `security.*_roles`) ignores the `ActorRef` it is given and asks the
current request's security token. That is right for the session API and the pages. A host whose MCP tools act for
another principal than the request's user (a service token, an agent) must configure `security.access_checker` with a
checker that resolves the permissions of the given actor.

**Token levels are the host's to cap.** The kit enforces exactly what the principal's grant says. A host that issues API
or agent tokens decides which grants a token may carry — for example `view` for reporting tokens, `issue` only together
with the `fiscal` tick for a trusted integration, and never `manage` (the settings have no API operation in 0.1.0
anyway) — and builds the `InvoiceApiGrant` accordingly in its authenticator or agent tool.

## Checks, in order

1. Tenant out of the principal's reach, feature gate off, unknown or other tenant's invoice ⇒ 404 `ACCESS_001`.
2. The grant does not cover the operation (level, `amounts` on every operation, `destructive` for `draft.delete`,
   `fiscal` for `invoice.issue` / `invoice.send`) ⇒ 403 `TOKEN_001`. On the `mcp` channel the fiscal tools are refused
   unless `api.mcp.allow_fiscal` (Q-IK-16).
3. The person lacks the permission (the kit's access checker) ⇒ `ACCESS_002`, answered with `security.deny_status`
   (404 by default).
4. Rate limit `rate_limits.api` per token (else per actor) ⇒ 429 `RATE_001` + `Retry-After`; the issue, send and PDF
   buckets apply as on the pages.
5. Writes: `Content-Type: application/json` (HTTP) else 415 `INPUT_002`; a replayed outcome carries
   `Idempotent-Replayed: true` and the body as it stood at the commit (a replayed `invoice.issue` shows the document
   `pending`, a replayed `invoice.send` no `mail_ref`); `Idempotency-Key` on every POST else 400
   `IDEMP_001` (1 – 128 visible ASCII characters); the outcome is stored `api.idempotency_hours` (default 24, 1 to 168) per tenant + key +
   operation and replayed for the same body; another body ⇒ 422 `IDEMP_002`. `If-Match: "<version>"` on
   `draft.update`, `draft.delete` and `invoice.issue` else 412 `VERSION_001`.

**CSRF**: a cross-site form cannot send `application/json`, `Idempotency-Key` or `If-Match`, so the API needs no CSRF
token even when it authenticates through the session.

## Shapes

Success: `{"data": …}`; lists add `{"meta": {"page": 1, "per_page": 25, "total": 42}}`. Error:
`{"error": {"code": "INV_001", "message": "…", "details": {…}}}` with `details.errors` (field ⇒ translation key) for
`INPUT_001`, `details.missing` for `INV_003`, `details.reason` for `INV_005`. Messages are static English, without ids,
names or amounts. Untrusted text (descriptions, names) is returned as data, never rendered.

Amounts are integers in minor units with the invoice's `currency` and `exponent`; quantities and rates are `e4`
integers. An invoice:

```json
{"id": "0193…", "type": "invoice", "lifecycle": "issued", "number": "F2026-00042", "series_key": "default",
 "series_label": "F{YYYY}-{NUM:5}", "issue_date": "2026-11-29", "due_date": "2026-12-29", "currency": "EUR",
 "exponent": 2, "net": 10000, "tax": 2100, "total": 12100, "delivery": "not_sent", "payment": "unpaid",
 "pdf": "stored", "outstanding": 12100, "overdue": false, "version": 3,
 "customer": {"name": "…", "tax_id": "…", "country": "ES", "…": "…"},
 "lines": [{"position": 0, "description": "…", "quantity_e4": 10000, "unit_price": 10000, "discount_percent_e4": null,
            "discount": null, "base": 10000, "tax_category": "standard", "tax_rate_e4": 210000, "supply_kind": "services"}],
 "groups": [{"category": "standard", "rate_e4": 210000, "base": 10000, "tax": 2100}]}
```

## Operations

| Operation | HTTP | Tool | Grant | Input | Data |
|---|---|---|---|---|---|
| `invoices.list` | `GET /invoices` | `invoice_list` | view + amounts | `type[]`, `lifecycle[]`, `delivery[]`, `payment[]`, `overdue`, `customer` (`type:id`), `series_key` (repeatable, ≤ 50, `^[a-z][a-z0-9_-]{0,31}$`, historic keys allowed), `from`, `to`, `currency`, `source`, `q`, `sort`, `direction`, `page`, `per_page` | invoice rows + meta |
| `invoice.get` | `GET /invoices/{id}` | `invoice_get` | view + amounts | — | invoice with lines, groups, deliveries |
| `invoice.pdf` | `GET /invoices/{id}/pdf` | `invoice_pdf_info` | view + amounts | — | HTTP: the PDF bytes (hash re-checked); tool: `{number, sha256, bytes}` |
| `series.list` | `GET /series` | `invoice_series_list` | view + amounts | `type` | `[{key, label, format, default, next_number}]`, `meta.in_use` (every key with documents) |
| `series.totals` | `GET /series/totals` | `invoice_series_totals` | view + amounts | the list filters | `[{series_key, series_label, count, per_currency: [{currency, count, net, tax, surcharge, withholding, total}]}]` |
| `source.ledger` | `GET /sources/{type}/{id}/ledger` | `invoice_source_ledger` | view + amounts | — | `{currency, source_total, issued_total, draft_total, remaining, percent, invoices}` |
| `draft.create` | `POST /invoices` | `invoice_draft_create` | issue + amounts | `source` (`type:id`) or blank; `customer` (object) or `customer_ref`; `series_key`, `currency`, `locale`, `due_date`, `operation_date`, `payment_terms`, `customer_notes`, `internal_notes`, `rate` (`{per_eur, date}`, stored as manual), `lines[]` | 201 `{id, version}` |
| `draft.update` | `PATCH /invoices/{id}` | `invoice_draft_update` | issue + amounts | as create (absent fields kept; `lines` replaces the set) | `{id, version}` |
| `draft.delete` | `DELETE /invoices/{id}` | `invoice_draft_delete` | issue + amounts + destructive | — | `{id, deleted: true}` |
| `invoice.issue` | `POST /invoices/{id}/issue` | `invoice_issue` | issue + amounts + fiscal | `confirm_over_invoicing` | `{id, number, version, pdf, verifactu, warnings}` |
| `invoice.send` | `POST /invoices/{id}/send` | `invoice_send` | issue + amounts + fiscal | `recipients[]`, `subject`, `body`, `locale` | `{id, number, recipients, mail_ref}` |

A line: `{description, quantity_e4, unit_price, tax_rate_e4, tax_category (standard|exempt), supply_kind (goods|services),
discount_percent_e4?, discount?, exemption_code?, exemption_reason?, product_ref?, sku?, source_line_ref?}`.

## Codes

| Code | HTTP | Meaning |
|---|---|---|
| `INV_001` | 409 | stale version |
| `INV_002` | 409 | not allowed in this state |
| `INV_003` | 422 | issue prerequisites missing (`details.missing`: issuer fields, `rate`) |
| `INV_004` | 422 | series unknown or unavailable |
| `INV_005` | 409 | number taken by an overlapping series format (`details.reason: series_overlap`) |
| `INV_009` | 503 | sending unavailable |
| `INV_011` | 409 | PDF not ready (`Retry-After`) |
| `INV_012` | 409 | settings stale |
| `INV_013` | 409 | issue date earlier than the series' latest (chronology) |
| `INPUT_001` / `INPUT_002` / `INPUT_003` | 422 / 415 / 404 | invalid input (bad JSON included) / media type / unknown operation (reserved: the call takes the enum, an unknown HTTP path is a routing 404) |
| `IDEMP_001` / `IDEMP_002` | 400 / 422 | missing key / key reused with another body |
| `VERSION_001` | 412 | missing `If-Match` |
| `ACCESS_001` / `ACCESS_002` | 404 / deny_status | not found / person denied |
| `TOKEN_001` | 403 | grant does not cover the operation |
| `RATE_001` | 429 | rate limited (`Retry-After`) |
| `CONFLICT_001` / `CONFLICT_002` | 409 | lock conflict (`Retry-After`, `X-Conflict-Code`) / after a partial commit |
