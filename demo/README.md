# Invoice Kit Bundle demos

| Demo | Symfony | PHP | URL |
|---|---|---|---|
| `symfony7` | 7.4 | 8.4 | http://localhost:8273 |
| `symfony8` | 8.1 | 8.5 | http://localhost:8272 |

```bash
make up-symfony8      # prints "Demo started at: http://localhost:8272"
make setup-symfony8   # composer install + database
make down-symfony8
```

- FrankenPHP **worker mode** by default (`FRANKENPHP_MODE=worker`: kernel kept alive, not reset between requests);
  `classic` in `.env` + recreate.
- Users `ana` (reads), `mia` (drafts, issues, sends) and `admin` (also the settings), password `demo`. Start as
  `admin`: **Settings** (issuer), **New invoice** (customer + one line), **Issue**, **Download PDF**, **Send**.
- PDFs through ReportKit's closed Dompdf runner (`documents.report_kit: true`); e-mail through Symfony Mailer on the
  null transport (nothing leaves the demo, the delivery is recorded on the invoice).
- Pages use **UiKit**'s demo platform layout and default theme (REQ-DEMO-014: no CSS framework, no CDN); forms are
  **FormKit** forms (REQ-DEMO-015).
- The port is bound to 127.0.0.1. The database is a passwordless MySQL on the private Compose network (demo only); the
  kit's secret-box key and `APP_SECRET` are generated into `.env` on the first start.
- `make demo-smoke` from the repository root boots each demo in turn and expects HTTP 200 (REQ-TEST-011);
  `make test-e2e` runs the Playwright suite against the running `symfony8` demo (REQ-DEMO-013).

See [DEMO-FRANKENPHP.md](../docs/DEMO-FRANKENPHP.md).
