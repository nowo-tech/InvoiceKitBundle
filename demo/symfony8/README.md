# Invoice Kit Bundle demo (Symfony 8.1)

FrankenPHP worker mode (kernel kept alive, not reset), MySQL 8.4, UiKit + FormKit, ReportKit PDFs, Symfony Mailer on
the null transport. Start it with `make up` and open http://localhost:8272.

Sign in as `admin` / `demo`, fill the issuer under **Settings**, then **New invoice** → **Issue** → **Download PDF**
→ **Send**. `ana` only reads; `mia` drafts, issues and sends.

`make test-e2e` runs the Playwright suite against the running demo; `make demo-screenshots` refreshes the README
screenshots (on a fresh stack).

See [../README.md](../README.md) and [DEMO-FRANKENPHP.md](../../docs/DEMO-FRANKENPHP.md).
