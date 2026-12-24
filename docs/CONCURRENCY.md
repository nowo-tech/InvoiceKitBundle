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
| Send | claim + mail + record | invoice `FOR UPDATE`; on the API the `Idempotency-Key` row is claimed (pending) in the first unit | `INV_011`, `INV_009`; a pending key ⇒ `CONFLICT_001` + `Retry-After`; record unit ⇒ `CONFLICT_002` (the mail left) |
| Rectifying draft create (block B) | 1 | — (plain read of the original before the unit; insert only) | — |
| Issue of a rectifying invoice (block B) | 2 + render | rectifying draft → **original** (`FOR UPDATE`, re-read under the lock) → sequence row | as the issue, plus 422 `INV_014` (cumulative limit per currency, checked under the original's lock) |
| Pro-forma convert (block B) | 1 | the invoice draft is inserted and flushed first, then the pro-forma `FOR UPDATE` and re-checked | `INV_002` (a concurrent conversion waits and is refused, its insert rolled back) |
| Pro-forma withdraw (block B) | 1 | pro-forma `FOR UPDATE` | `INV_002` |
| Settings / issuer | 1 | settings / issuer row `FOR UPDATE`; first insert caught on the key | `INV_012` |
| API writes | as above | idempotency record in the same unit | `IDEMP_002` |

**Send is at least once.** The mail leaves between the claim unit and the record unit. A final lock conflict while
recording answers `CONFLICT_002` (do not retry: the customer has the mail, the delivery row may be missing). On the API,
two calls with the same `Idempotency-Key` mail once:

- The first unit stores the key's row as pending under the invoice lock, with a random nonce of the call. A concurrent
  call is refused on that row: by the pre-check once it is committed, or by the key's unique row when both units ran
  at the same time (409 `CONFLICT_001` + `Retry-After`, before any mail).
- A claim unit that is rolled back and replayed (a deadlock or lock wait at its flush) takes the key's row as its own
  only when the nonce matches. A row another call claimed in between is refused before the mail, and the call answers
  that call's outcome (or `CONFLICT_001` while it is pending).
- The record unit completes the row with the outcome.
- When the hand-over fails (`INV_009`), the call deletes its own pending row, so the same request can be retried. If
  that delete fails too, the call still answers `INV_009` and the row stays pending.

A process that dies between the units, or a pending row that could not be deleted, leaves the key pending until the
idempotency purge (`nowo:invoice-kit:api:purge-idempotency`, rows older than `api.idempotency_hours`: default 24, 1 to
168): the key answers `CONFLICT_001` meanwhile, never a second mail.

**Issue participants are replayed.** `InvoiceIssueParticipantInterface::participate()` runs inside issue unit 1, so a
deadlock replay calls it again in a fresh transaction. A participant must be idempotent, write only through the same
connection and transaction, and do no external I/O (contract §5).

**Rectifying invoices of one original** (block B). The cumulative limit is the original's own column
(`rectified_total_minor`), read and written under the original's row lock in the rectifying invoice's issue unit: no
range or shared lock, no `SUM` over the other rectifying invoices, and no locking read before an insert in the same unit
(the draft is inserted by its own unit, from a plain read). Two people issuing rectifying invoices of one original at
the same time serialise on the original's row: the second re-reads it after the first committed and is refused when the
sum would exceed the original (422 `INV_014`, its number not drawn). A full rectifying draft made while the original
was untouched is checked again the same way: if another rectifying invoice (an increase included) was issued
meanwhile, the full one is refused under the lock (`INV_014`, `error.rectification_full_partial`). `RectificationRaceTest` covers the interleaving on
every engine (the second unit rolled back and replayed after the first committed) and the held lock on MySQL, MariaDB
and PostgreSQL (409 `CONFLICT_001`, nothing written).

Lock order: invoice row before sequence row (a rectifying invoice: its draft, its original, the sequence row). The number is drawn and written in the same transaction: a rollback
returns it (gapless). The Database CI job runs the suite on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 16, in UTC and
Europe/Madrid, including a lock-wait test on MySQL / MariaDB (a second connection holding the sequence row) and two-connection send
races (`SendClaimRaceTest`: a replayed claim unit on every engine, a claim collision on MySQL, MariaDB and PostgreSQL).
