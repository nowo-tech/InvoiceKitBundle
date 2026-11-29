# Invoice Kit Bundle demo (Symfony 7.4)

FrankenPHP worker mode (kernel kept alive, not reset), MySQL 8.4, UiKit + FormKit, ReportKit PDFs, Symfony Mailer on
the null transport. Start it with `make up` and open http://localhost:8273.

Sign in as `admin` / `demo`, fill the issuer under **Settings**, then **New invoice** → **Issue** → **Download PDF**
→ **Send**. `ana` only reads; `mia` drafts, issues and sends.

See [../README.md](../README.md) and [DEMO-FRANKENPHP.md](../../docs/DEMO-FRANKENPHP.md).
