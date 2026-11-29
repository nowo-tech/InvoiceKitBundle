# FrankenPHP worker mode audit (kernel not reset between requests)

| Field | Value |
|-------|-------|
| Package | `nowo-tech/invoice-kit-bundle` (`symfony-bundle`) |
| Audited revision | 0.1.0 (block A, PR #1) |
| Audit date | 2026-11-29 |
| Method | Manual review of every file under `src/` (application services, API operations, Doctrine store and transaction runner, Symfony adapters, controllers, DI) + PHPStan FrankenPHP classic / worker-strict / hardening rulesets + Igor |
| **Verdict** | ✅ **Compatible with scenario B, kernel reset false (REQ-RUNTIME-002)**: no service keeps request, person or tenant data; the kit's entity manager is cleared after every unit and recreated when a failure closed it |

## Table of contents

- [Execution model assumed](#execution-model-assumed)
- [Summary](#summary)
- [Services reviewed](#services-reviewed)
- [Boundary events](#boundary-events)
- [Worker tests](#worker-tests)
- [Usage recommendations in worker mode](#usage-recommendations-in-worker-mode)
- [Re-audit triggers](#re-audit-triggers)

## Execution model assumed

FrankenPHP worker mode boots the Symfony kernel once per worker and serves many requests with the same container.
This audit assumes the **strict** variant: the kernel is **not** rebooted between requests, so every shared service,
static property and PHP global survives from one request to the next. Two scenarios are evaluated:

- **A — kernel not rebooted, `services_resetter` still runs.**
- **B — no reset at all:** any per-request state kept in a service leaks into the next request.

A bundle that is safe under **B** is safe under **A**, under classic mode and under PHP-FPM.

## Summary

| Area | Status | Notes |
|------|--------|-------|
| Mutable state in shared services | ✅ | None: services are `readonly` or have no property written after construction |
| Static properties / `static` locals | ✅ | Only immutable tables (`Currency` exponents, `Iban` lengths, bundled VAT rates) and pure static helpers |
| `ResetInterface` / `kernel.reset` | ✅ N/A | Nothing to reset; no memo or cache |
| Tenant, actor, issuer, series, brand | ✅ | Resolved per call through the host ports (contract §20); never cached |
| Superglobals, `$_ENV`, `putenv`, `ini_set`, `setlocale`, timezone | ✅ | None used; dates use the tenant zone from the tenant port per call |
| Doctrine / EntityManager | ✅ | `DoctrineTransactionRunner` clears the private manager after every unit (on a shared manager it detaches only the kit's entities), resets a closed manager through the registry before use, never flushes host changes |
| Output, headers, `exit`, shutdown functions | ✅ | None |
| Resources held open | ✅ | None; PDFs are strings in memory, mail goes through the host's sender |
| Rate limits, idempotency | ✅ | Stored in the Symfony RateLimiter storage and the idempotency table, not in the process |
| Memory growth across requests | ✅ | Worker test asserts < 4 MiB growth over 500 page requests after warm-up in one kernel |
| PHPStan FrankenPHP rulesets | ✅ | `ruleset-classic.neon`, `ruleset-worker-strict.neon`, `ruleset-hardening.neon` in `phpstan.neon.dist` |
| Igor (REQ-CS-008) | ✅ | `composer igor` clean (the `@igor-ignore` notes mark the entity manager calls of the runner) |

## Services reviewed

| Service group | Mutable state | Scenario A | Scenario B |
|---------------|---------------|------------|------------|
| `Application\*` services (drafts, issuer, delivery, documents, reader, settings, personal data), `Application\Support\*` | none (`readonly` dependencies) | ✅ | ✅ |
| `Api\InvoiceApiOperations` and API value objects | none; the principal travels with each call | ✅ | ✅ |
| `Infrastructure\Doctrine\DoctrineTransactionRunner`, `DoctrineInvoiceStore`, `DatabaseDocumentStore`, `ImmutabilityGuard`, `InvoiceMetadataListener` | none; the manager is fetched from the registry per call | ✅ | ✅ |
| `Infrastructure\Crypto\SodiumSecretBox`, `Bridge\DoctrineEncrypt\*` | none; keys are constructor configuration | ✅ | ✅ |
| `Infrastructure\Symfony\Port\*` (tenant, actor, access, feature gate, series, issuer, brand, mailer, rate limiter, texts, ids) | none; the actor is read from the token storage per call | ✅ | ✅ |
| Controllers, forms, route loaders, API controller, exception listener, console commands | none | ✅ | ✅ |
| `Bridge\ReportKit\ReportKitInvoiceRenderer` | none; one render per call | ✅ | ✅ |

## Boundary events

None needed: no service holds per-request data. Units of work are opened and closed inside each call by the
transaction runner, which also clears the kit's entity manager on the way out.

## Worker tests

| Test | What it proves |
|------|----------------|
| `tests/Integration/Ui/WorkerModeTest::testAlternatingTenantsAndPeopleOnOneKernelNeverLeak` | One kernel (`disableReboot()`, services resetter never called), 600 `GET /invoices` requests alternating two tenants and two people, the view permission revoked every third request: each page shows only its tenant's invoices, a revoked permission answers 404 on that request, memory grows < 4 MiB after the first 100 requests |
| `tests/Integration/Database/GuardRunnerAccessTest::testPrivateManagerIsClosedAndResetAfterAFailure`, `::testSharedHostIssuesAndRefusesPendingHostChanges` | A closed private entity manager is reset before the next unit; on a shared manager the kit never flushes the host's pending changes |

## Usage recommendations in worker mode

- Run with `FRANKENPHP_MODE=worker` (the demos do) and keep the host's own entity managers cleared at every boundary
  (REQ-RUNTIME-002 rule 7).
- Give the kit its private entity manager (the default) unless the host is a single-manager / DDD host.
- Keep the host's port implementations (tenant, actor, access) stateless as well; they are called on every request.

## Re-audit triggers

- A new service with a property written after construction, a memo or a cache.
- A new bridge holding a client, a stream or a lock.
- A change in the transaction runner or the entity manager handling.
