# Installation

## Table of contents

- [Requirements](#requirements)
- [Composer](#composer)
- [Enable the bundle](#enable-the-bundle)
- [Configuration file](#configuration-file)
- [Tables](#tables)
- [Routes](#routes)
- [Verify](#verify)
- [Demo](#demo)
- [Symfony Flex recipe](#symfony-flex-recipe)

## Requirements

- PHP 8.2 – 8.6 with `ext-sodium`
- Symfony 7.4 or 8.x
- Doctrine ORM 3.x (DBAL 3.8+ or 4)
- SQLite, MySQL 8.4, MariaDB 11.4 or PostgreSQL 16 (all tested)
- `nowo-tech/ui-kit-bundle` and `nowo-tech/form-kit-bundle` (installed as dependencies) for the pages

## Composer

```bash
composer require nowo-tech/invoice-kit-bundle
```

## Enable the bundle

Symfony Flex registers the bundle automatically. Manual registration:

```php
// config/bundles.php
return [
    // ...
    Nowo\InvoiceKitBundle\NowoInvoiceKitBundle::class => ['all' => true],
];
```

## Configuration file

The bundle is off until `enabled: true`. It uses its own entity manager `nowo_invoice_kit` by default (declare it in
`doctrine.yaml`), or the default one with `doctrine.entity_manager: null`:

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
            k1: '%env(INVOICE_KIT_KEY)%'   # base64 of 32 random bytes, never committed
    ui: { enabled: true }
```

Generate the key once and keep it in your secrets: `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`.
All options: [CONFIGURATION.md](CONFIGURATION.md).

## Tables

Create the `<prefix>invoice*` tables with Doctrine migrations (`doctrine:migrations:diff` on the kit's manager) or
with the DDL in [UPGRADING.md](UPGRADING.md) ("To 0.1.0").

## Routes

```yaml
# config/routes/nowo_invoice_kit.yaml
invoices:
    resource: .
    type: nowo_invoice_kit_ui
invoicing_settings:
    resource: .
    type: nowo_invoice_kit_settings_ui
```

The JSON API (`nowo_invoice_kit_api`) is off by default; see [API.md](API.md).

## Verify

```bash
php bin/console debug:config nowo_invoice_kit
php bin/console debug:router | grep nowo_invoice_kit
```

## Demo

See [Demo with FrankenPHP](DEMO-FRANKENPHP.md).

## Symfony Flex recipe

When using Symfony Flex, the recipe at `.symfony/recipe/nowo-tech/invoice-kit-bundle/1.0/` copies
`config/packages/nowo_invoice_kit.yaml` (disabled, with the `INVOICE_KIT_KEY` placeholder). See `post-install.txt` in
the recipe for the next steps after `composer require`.
