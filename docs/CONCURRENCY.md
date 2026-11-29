# Concurrency

Every write is one transaction-doctrine write unit on the kit's entity manager (REQ-RUNTIME-003): replayed after a
deadlock or a lock wait timeout, 409 `CONFLICT_001` + `Retry-After` + `X-Conflict-Code` after the last attempt, or
`CONFLICT_002` without `Retry-After` when an earlier unit of the same request already committed. Side effects (events,
audit, mail, PDF render) run after the commit. The kit never flushes, clears, resets or closes the host's entity
manager; with the shared manager it refuses to start a unit while the host has pending changes.

| Path | Units | Locks | Conflicts |
|---|---|---|---|
| Draft create | 1 | — | — |
| Draft edit, internal notes | 1 | invoice `FOR UPDATE`, version compared | `INV_001` |
| Draft delete | 1 | invoice `FOR UPDATE` | `INV_001`, `INV_002` |
| Issue | 2 + render | invoice → sequence row (`FOR UPDATE`, chronology guard) | `CONFLICT_001`, `INV_005`, `INV_013`; unit 2 ⇒ `CONFLICT_002` |
| Store document (unit 2, retries) | 1 | invoice `FOR UPDATE`; idempotent (pending/failed → stored) | — |
| Send | claim + mail + record | invoice `FOR UPDATE` | `INV_011`, `INV_009` |
| Settings / issuer | 1 | settings / issuer row `FOR UPDATE`; first insert caught on the key | `INV_012` |
| API writes | as above | idempotency record in the same unit | `IDEMP_002` |

Lock order: invoice row before sequence row. The number is drawn and written in the same transaction: a rollback
returns it (gapless). The Database CI job runs the suite on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 16, in UTC and
Europe/Madrid, including a lock-wait test on MySQL / MariaDB (a second connection holding the sequence row).
