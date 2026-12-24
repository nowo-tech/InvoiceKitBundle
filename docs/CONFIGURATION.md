# Configuration

The full tree with defaults is in [CONTRACT.md §17](CONTRACT.md#17-configuration); unknown keys are refused. This page
explains the keys a host usually sets.

## Table of contents

- [Minimal setup](#minimal-setup)
- [Host ports](#host-ports)
- [Retention](#retention)
- [Series](#series)
- [Secrets](#secrets)
- [Documents and sending](#documents-and-sending)
- [Exchange rates](#exchange-rates)
- [VIES (block B)](#vies-block-b)
- [Rate limits](#rate-limits)
- [API](#api)

## Minimal setup

```yaml
# config/packages/doctrine.yaml
doctrine:
    orm:
        default_entity_manager: default
        entity_managers:
            default: { connection: default }
            nowo_invoice_kit: { connection: default }

# config/packages/nowo_invoice_kit.yaml
nowo_invoice_kit:
    enabled: true
    feature: { default_enabled: true }
    secrets:
        keys:
            k2026: '%env(INVOICE_KIT_KEY)%'   # base64 of 32 random bytes
    ui: { enabled: true }
```

Mount the routes where you want them:

```yaml
# config/routes/nowo_invoice_kit.yaml
invoices:
    resource: .
    type: nowo_invoice_kit_ui
    prefix: /customers
invoicing_settings:
    resource: .
    type: nowo_invoice_kit_settings_ui
    prefix: /organization
```

## Host ports

Each port is a service id; `null` keeps the default (see [CONTRACT.md §5](CONTRACT.md#5-host-ports)):
`tenant_resolver`, `feature_gate`, `security.actor_resolver`, `security.access_checker`, `actor_directory`,
`audit_sink`, `issue_participant`, `issuer.provider` (with `issuer.storage: provider`), `series.provider`,
`customers.provider`, `tax.rate_catalogue`, `tax.tax_id_validator`, `tax.exchange_rates`, `tax.vies_checker` (block B),
`documents.renderer`,
`documents.store`, `brand.provider`, `mail.sender`, `secrets.box`. Source providers are autoconfigured by their
interface (tag `nowo_invoice_kit.source`).

Permissions: `security.access_roles` (view), `issue_roles`, `manage_roles` and `amounts_roles`, or the answers of
`security.access_checker`. Every invoice read and write also needs `amounts_view`; since 0.3.0 the settings page and
`InvoiceSettingsServiceInterface` need `manage` alone (they show no amount), so map `manage` only to the people who
may change the issuer, retention and e-mail texts.

## Retention

```yaml
nowo_invoice_kit:
    retention:
        default_years: 6   # what a tenant without a saved setting gets
        min_years: 4       # the lowest value a tenant may save (the floor)
```

The default of 6 years follows Código de Comercio art. 30 (books and supporting documents are kept 6 years from the
last entry). The floor of 4 is the lowest value the kit accepts for a tenant (`min_years` and `default_years` both
accept 4 to 30): 4 years is the general prescription period of the Spanish tax obligations (Ley General Tributaria
art. 66), which is shorter than the commercial duty. A host that must keep the commercial 6 years should set
`min_years: 6`, so that no tenant can save a lower value.

## Series

```yaml
nowo_invoice_kit:
    series:
        defaults: { invoice: 'F{YYYY}-{NUM:5}', rectifying: 'R{YYYY}-{NUM:5}', proforma: 'P{YYYY}-{NUM:5}' }
        labels: { invoice: 'Invoices', rectifying: 'Rectifying invoices', proforma: 'Pro-forma invoices' }
```

`labels` name the default series on the pages, the series filter and the PDF (one line, 1 – 100 characters; each
invoice keeps the label it was issued with). A host catalogue (`series.provider`) brings its own labels.

Formats: `{YYYY}`, `{YY}`, `{MM}`, `{SERIES}`, exactly one `{NUM}` / `{NUM:n}`, literals `A-Z a-z 0-9 / . _ -`, at most
60 characters. Numbers are unique per tenant across types and series: a host catalogue should refuse overlapping
formats with `Nowo\InvoiceKitBundle\Domain\Numbering\NumberFormat::overlaps()`.

## Secrets

With `issuer.storage: kit` (default) the container build fails unless one of these is configured:

- `secrets.keys`: key id (`a-z0-9_-`, ≤ 16) ⇒ base64 32-byte key, e.g.
  `php -r 'echo base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_keygen());'`. The first key seals; every key
  listed opens, so add the new key first and keep the old one while values sealed with it exist.
- `secrets.box: Nowo\InvoiceKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptInvoiceSecretBox` with DoctrineEncrypt
  installed. `secrets.doctrine_encrypt.profile` is the name of a DoctrineEncrypt profile (a key of
  `nowo_doctrine_encrypt.profiles`; `null` = its `default_profile`); `secrets.doctrine_encrypt.key_id` is the kit's own
  label written into each sealed value (DoctrineEncrypt profiles have no key ids of their own). Values sealed under
  another label do not open, so change the label only together with a re-seal of the stored IBANs. Use an
  authenticated encryptor (Halite or Defuse):

```yaml
nowo_doctrine_encrypt:
    default_profile: default
    profiles:
        default:
            encryptor_class: Halite
            secret_directory_path: '%kernel.project_dir%/var/secrets'
        invoicing:
            encryptor_class: Halite
            secret_key_env_var: '%env(INVOICING_HALITE_KEY)%'

services:
    Nowo\InvoiceKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptInvoiceSecretBox:
        arguments:
            $registry: '@Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface'
            $profile: invoicing
            $keyId: v1

nowo_invoice_kit:
    secrets:
        box: Nowo\InvoiceKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptInvoiceSecretBox
        doctrine_encrypt: { profile: invoicing, key_id: v1 }
```

## Documents and sending

- `documents.report_kit: true` renders PDFs with ReportKit (install `nowo-tech/report-kit-bundle`), or set
  `documents.renderer` to your own service. Without a renderer, issued invoices keep `pdf_status: failed` until one
  exists; `nowo:invoice-kit:documents:render` retries them.
- `mail.symfony_mailer: { enabled: true, from: billing@example.com }` sends through Symfony Mailer, or set
  `mail.sender` (for example to send from each tenant's verified domain).
- Logos (issuer and brand): PNG or JPEG `data:` URIs, at most 512 KiB; SVG is refused.

## Exchange rates

A non-euro invoice of a Spanish issuer needs a rate per euro. With `tax.exchange_rates` the draft gets the port's rate
(`ecb`); at issue an `ecb` rate dated another day is re-fetched once, and the port's answer is frozen even when it is
dated earlier than the issue date (the latest published ECB rate on weekends and holidays). A rate typed on the draft is
always `manual`.

## VIES (block B)

`tax.vies_checker`: the service id of an `InvoiceViesCheckerInterface` adapter (`check(country, vatNumber):
ViesResult`); the kit asks it outside its write units for a business customer with a tax id in another EU member state,
on every draft create / edit and before the issue. Keep the gateway and its keys in the host, answer within your own
timeout and return `ViesResult::unavailable()` on failure (a throw counts as unavailable). Without it every answer is
unavailable: domestic VAT unless the person confirms the reverse charge at the issue (audited).

## Rate limits

`rate_limits.<send|preview|issue|pdf|api>: { limit, interval, limiter }` (sliding window on `cache.app`; `limit: 0`
turns a bucket off; `limiter` is the id of your own `RateLimiterFactory`).

## API

`api.enabled` (operations layer), `api.http.enabled` (JSON routes, loader `nowo_invoice_kit_api`), `api.prefix`
(`/api`), `api.http.authenticator`, `api.mcp.allow_fiscal`, `api.idempotency_hours`. See [API.md](API.md).
