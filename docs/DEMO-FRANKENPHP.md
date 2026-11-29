# Demo with FrankenPHP (worker mode)

## Table of contents

- [Run it in development](#run-it-in-development)
- [Run it in production mode](#run-it-in-production-mode)
- [Services](#services)
- [PHP version policy](#php-version-policy)
- [Worker and classic mode](#worker-and-classic-mode)
- [Development tools](#development-tools)
- [Bundle registration](#bundle-registration)
- [Makefile targets](#makefile-targets)
- [Timeouts](#timeouts)
- [Troubleshooting](#troubleshooting)

## Run it in development

```bash
cd demo/symfony8
make up       # http://localhost:8272 (bound to 127.0.0.1); the Symfony 7.4 demo: demo/symfony7, port 8273
make setup    # composer install + database
make down
```

From the repository root, `make demo-smoke` boots each demo in turn, expects HTTP 200 on `/` and stops it
(REQ-TEST-011; CI runs it on every push and pull request). `make test-e2e` runs the Playwright suite against the
running `demo/symfony8` (`make -C demo up-symfony8` first); `make demo-screenshots` refreshes `docs/images/demo/*.webp`
on a fresh stack (REQ-DEMO-013).

The development stack runs `APP_ENV=dev`, `APP_DEBUG=1`, the Web Profiler, the Debug bundle, Nowo Twig Inspector and
Nowo Hot Reload (Mercure + `hot_reload` in both Caddyfiles; see [Development tools](#development-tools)).

## Run it in production mode

The image is the same; the environment decides:

1. Copy `.env.example` to `.env` and set `APP_ENV=prod`, `APP_DEBUG=0`, `FRANKENPHP_MODE=worker` and a real
   `DATABASE_URL`, `MAILER_DSN` and `INVOICE_KIT_DEMO_KEY` (from your secret store; the demo generates a throwaway
   one).
2. Install without dev packages and warm the cache:

   ```bash
   docker compose run --rm --no-deps --entrypoint composer php install --no-dev --optimize-autoloader --no-interaction
   docker compose run --rm --no-deps --entrypoint php php bin/console cache:warmup --env=prod
   ```

3. Start it: `docker compose up -d`. The entrypoint keeps `docker/frankenphp/Caddyfile` (worker mode). The Hot
   Reload, Twig Inspector, Web Profiler and Debug bundles are registered for `dev` / `test` only, so they are not
   loaded in `prod`; Hot Reload also refuses production (`allow_production: false`).
4. Drop the `Caddyfile.dev` volume from `docker-compose.yml` and put the server behind your TLS proxy, or set
   `SERVER_NAME` to your domain so Caddy obtains a certificate.

## Services

| Service | Image | Notes |
| --- | --- | --- |
| `php` | `dunglas/frankenphp:1-php8.5-alpine` | Symfony 8.1; the bundle mounted from the repository root through a Composer path repository |
| `db` | `mysql:8.4` (no host port, REQ-DEMO-006) | Passwordless root on the private Compose network (demo only, nothing secret in the repository) |

No mail server: `MAILER_DSN=null://null` discards the e-mails, the kit still records each delivery on the invoice.

## PHP version policy

Symfony 8 demos run on the **newest PHP minor published in the official FrankenPHP images** that the demo's
`require.php` (`>=8.4,<8.6`, capped by ReportKit) allows: today PHP **8.5** (`dunglas/frankenphp:1-php8.5-alpine`). The Symfony 7 demo
runs PHP 8.4 (`>=8.2,<8.6`). When FrankenPHP ships a newer PHP and the constraint allows it, the image moves in a
follow-up change (REQ-DEMO-010). The demos pin Symfony `7.4.*` and `8.1.*` (`extra.symfony.require`, REQ-DEMO-012).

## Worker and classic mode

`FRANKENPHP_MODE` lives in `.env` (template `.env.example`, default `worker`) and Compose passes it to the container;
it is not baked into the image.

- `worker` (default): `docker/frankenphp/Caddyfile`, `php_server { hot_reload; worker { file /app/public/index.php;
  watch } }`. The kernel boots once and is kept alive between requests, without a kernel reset.
- `classic`: the entrypoint copies `docker/frankenphp/Caddyfile.dev` (plain `php_server { hot_reload }`, one process
  per request, no-cache headers).

Switch by editing `.env` and recreating the container (`docker compose up -d`); a plain `restart` does not reload the
environment and no rebuild is needed. `APP_SECRET` and `INVOICE_KIT_DEMO_KEY` (the base64 32-byte key of the kit's
secret box, which seals the issuer IBAN) are generated into `.env` by the entrypoint on the first start: nothing
secret-like is committed.

## Development tools

| Tool | Package (`require-dev`) | Registered for |
| --- | --- | --- |
| Web Profiler (toolbar, `/_profiler`) | `symfony/web-profiler-bundle` `7.4.*` / `8.1.*` | `dev`, `test` |
| Debug (`dump()` server) | `symfony/debug-bundle` `7.4.*` / `8.1.*` | `dev` |
| Nowo Twig Inspector | `nowo-tech/twig-inspector-bundle` | `dev`, `test` |
| Nowo Hot Reload (`config/packages/dev/nowo_hot_reload.yaml`) | `nowo-tech/hot-reload-bundle` | `dev`, `test` |

`config/packages/dev/twig.yaml` turns the Twig cache off and `docker/php-dev.ini` sets `opcache.revalidate_freq=0`, so
changes show on refresh.

## Bundle registration

```php
// demo/symfony8/config/bundles.php
Nowo\TransactionDoctrine\Symfony\NowoTransactionDoctrineBundle::class => ['all' => true],
Nowo\ReportKitBundle\NowoReportKitBundle::class                       => ['all' => true],
Nowo\InvoiceKitBundle\NowoInvoiceKitBundle::class                     => ['all' => true],
```

`config/packages/nowo_invoice_kit.yaml` holds the bundle configuration: `enabled: true`, the feature on for the single
demo tenant (`feature.default_enabled: true`; the gate is off by default), the private entity manager
`nowo_invoice_kit` on the default connection (its tables are created by the entrypoint with `doctrine:schema:update
--em=nowo_invoice_kit`; a real host writes migrations), the issuer stored by the kit (`issuer.storage: kit`) with
`secrets.keys.demo` from `%env(INVOICE_KIT_DEMO_KEY)%`, PDFs through ReportKit's closed Dompdf runner
(`documents.report_kit: true`, `nowo-tech/report-kit-bundle` + `dompdf/dompdf`), sending through Symfony Mailer
(`mail.symfony_mailer`), `ui.enabled: true` and the access roles of the demo users. `config/routes.yaml` mounts the two
loaders: `nowo_invoice_kit_ui` (`/invoices…`) and `nowo_invoice_kit_settings_ui` (`/settings/invoicing`).

| User (password `demo`) | Roles | Can |
| --- | --- | --- |
| `ana` | `ROLE_USER` | read invoices and amounts, download stored PDFs |
| `mia` | `+ ROLE_BILLING` | create and edit drafts, DRAFT preview, issue, send |
| `admin` | `+ ROLE_ADMIN` | the settings: issuer, retention, e-mail template |

The main path: as `admin`, fill the issuer in **Settings**; **New invoice** with a customer and a line; **Issue** (the
number `F<year>-00001` is drawn at issue and the PDF is stored with its SHA-256); **Download PDF**; **Send** (recorded
on the invoice, the e-mail is discarded by the null transport).

The shell is UiKit's demo platform layout with UiKit's default theme and only `nowo-ui.css` from UiKit's asset package
(`nowo_ui_kit.css_framework: custom`, no CSS framework, no CDN; REQ-DEMO-014). Forms use FormKit (the demo login
`App\Form\LoginType` on the `demo` profile, the kit's own forms on its `invoice_kit` profile; REQ-DEMO-015); the
entrypoint runs `assets:install` so the UiKit and FormKit assets are served.

## Makefile targets

`make -C demo/symfony8 help` lists them: `up`, `down`, `restart`, `build`, `ensure-up`, `install`, `setup`,
`update-bundle`, `update-deps` (one-off container, REQ-MAKE-008), `test` (container and Twig lint), `test-coverage`
(the same lint: the demo has no PHPUnit suite), `verify` (HTTP 200 on `/`), `db-schema`, `cache-clear`, `shell`,
`logs`.

## Timeouts

The demo makes no external HTTP call and starts no subprocess. The only blocking work is the PDF render (Dompdf, in
process, no remote resource) at issue and on the DRAFT preview, bounded by PHP's `max_execution_time`; the null mailer
returns at once. A host with a real SMTP transport or a remote renderer sets the REQ-RUNTIME-001 hierarchy (transport
timeout < PHP `max_execution_time` < Caddy write timeout, plus FrankenPHP `max_wait_time`).

## Troubleshooting

- `Demo not ready (HTTP 000)` right after `make up`: the first `composer install` runs inside the container; wait and
  run `make -C demo/symfony8 up` again.
- Composer DNS errors on WSL: the Compose file pins public DNS servers for the `php` service.
- Caddy refuses to start with `hot_reload`: the directive needs the Mercure module and `order mercure after encode` in
  the global options (both Caddyfiles have it); a custom Caddyfile must keep them.
- Changes not visible in worker mode: `watch` restarts the workers on file changes; if a change is still not picked
  up, switch to `FRANKENPHP_MODE=classic` and recreate the container.
- No toolbar: check `APP_ENV=dev` and `APP_DEBUG=1` in `.env`, then recreate the container.
- Issued invoices stay `pdf_status: failed`: the PDF renderer is missing (`documents.report_kit: true` needs
  `nowo-tech/report-kit-bundle` and `dompdf/dompdf`); `bin/console nowo:invoice-kit:documents:render` retries them.
- Every invoice page answers 404: the feature gate is off (`feature.default_enabled: true`) or nobody is signed in.
