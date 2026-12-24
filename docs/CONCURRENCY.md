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
| Payment / refund / mark as paid (block D) | 1 | invoice `FOR UPDATE` + re-read; the key's payment by a plain read; insert; unique `(tenant_id, origin, idempotency_key)` backstop | `CONFLICT_001`, `INV_001`, `INV_002`; 422 `INV_017` / `INV_018` / `IDEMP_002` |
| Payment void (block D) | 1 | plain read of the payment outside the unit, then its invoice `FOR UPDATE` and the payment re-read | `CONFLICT_001`, `INV_001`, `INV_002`, 422 `INV_018` |
| Reminder (block D2) | claim + mail + record | invoice `FOR UPDATE` + re-read, reminder row inserted (unique `(tenant_id, invoice_id, step)`) | `CONFLICT_001`; record unit ⇒ `CONFLICT_002` (the mail left) |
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

**Payments** (block D). A payment, a refund and a mark-as-paid lock the existing invoice row first and re-read it under
the lock; the outstanding amount, the version and the lifecycle are checked on that row, so two people paying one
invoice at the same time serialise on it and the second is refused when it would pay more than is outstanding (422
`INV_017`, nothing written). The idempotency key's payment (unique per tenant and origin) is looked up by a plain read under that lock (no shared or
locking read before the insert); two requests with one key that both miss it meet on the unique key row: the loser's
unit is rolled back and it answers the winner's payment (a replay, nothing new written, no audit, no event) or 422
`IDEMP_002` for another request. A void reads the payment outside the unit, then locks its invoice and re-reads the
payment (a concurrent void is refused with 409 `INV_002`). `PaymentRaceTest` covers, with two people on two connections: a
payment interleaved with another person's on one invoice and one key reused on two invoices (every engine), a reminder
step claimed meanwhile by another sweep (every engine), and a held invoice row on MySQL, MariaDB and PostgreSQL (409
`CONFLICT_001`, nothing written, while a payment of another invoice goes through).

**Reminders are at most once per step.** The claim unit inserts the step's row and moves `last_reminder_step` under the
invoice lock and commits before the mail leaves: a concurrent or retried sweep re-computes the step on the locked row
and finds nothing due (the unique `(tenant_id, invoice_id, step)` row is the backstop). A mail that fails leaves the
step `failed` (not retried); a process that dies between the units leaves it `pending`, never re-sent:
`InvoiceReminderServiceInterface::stuckCount()` and the sweep command report those older than the grace period
(`--stuck-minutes`, default 30; exit 1) and claimed within the 7 days before it, so someone can check the mail log and a
single crash does not fail every later sweep. The candidates of a sweep are filtered in the
query by the step windows (no page of invoices waiting for their next interval can starve the ones due). The record unit's final lock
conflict answers `CONFLICT_002` (the mail left).
