# Pre-0.1.0 security and money-correctness audit

Reviewed the tracker, gates, usage sources, pricing, storage, reports, reconciliation,
commands, configuration and tests. This is a package-level review, not a proof of
security. Findings remain unfixed; no public API is changed in this audit.

## Findings

### High — Settlement can be lost between recording and gate execution

- **Location:** `src/Tracker.php:47-52`, `src/Tracker.php:139-161`,
  `src/Console/RetrySettlementsCommand.php:21-24`.
- **Scenario:** The accepted row is inserted with a null `settlement_failed_at`, then
  the process dies before the gate runs. The retry command selects only marked rows,
  so it never settles this call. A process death after the gate runs but before a
  durable acknowledgement likewise needs an idempotent retry. An enclosing caller
  transaction can also roll back the row after the gate has run.
- **Proposed fix:** Persist a pending settlement before invoking the gate and use a
  durable retry/outbox protocol that handles transaction boundaries. Require gates
  to enforce the authorization ID atomically, including after a crash. Consider
  migration and compatibility implications separately.
- **Evidence:** Code inspection; no process-kill reproduction was run.

### High — Invalid token usage can produce negative or overstated costs

- **Location:** `src/TokenUsage.php:15-24`, `src/Pricing/Price.php:54-59`.
- **Scenario:** `TokenUsage(0, -1)` with a positive output price yields a negative
  cost. Cache reads or writes can also exceed total input: 100 input tokens with
  300 cache reads charges for 300 cached tokens.
- **Proposed fix:** Reject negative counts and inconsistent cache totals, with
  checked arithmetic; validate provider-specific meanings before constructing
  usage. Decide how invalid provider data is recorded without losing the call.
- **Evidence:** Both calculations reproduced with PHP 8.4. Regression cases:
  `tests/Unit/AuditMoneyTest.php` (negative and excess cache counts).

### High — Price overflow loses the entire record

- **Location:** `src/Pricing/Price.php:54-59`, `src/Tracker.php:173-205`.
- **Scenario:** A cost larger than `PHP_INT_MAX`, for example `PHP_INT_MAX`
  input tokens and one output token at one nano each, promotes arithmetic to
  float and throws a return-type `TypeError`. Since cost is evaluated before
  `fill()`, the catch leaves an unsaved, largely empty call, which is still
  passed to the gate. There is no persisted row to reconcile or retry.
- **Proposed fix:** Check each multiplication and addition against the supported
  integer/storage range before performing it. Preserve token and request fields
  and record an explicit unpriced/error state when a cost cannot be represented;
  never pass a fabricated or truncated amount as a valid cost.
- **Evidence:** `TypeError` reproduced with PHP 8.4. Regression cases:
  `tests/Unit/AuditMoneyTest.php` and `tests/Feature/AuditStorageTest.php`.

### Medium — Caps can be exceeded by in-flight calls or recording failures

- **Location:** `src/Gates/CapOnlyGate.php:24-38`, `src/Gates/CapOnlyGate.php:58-67`,
  `src/Tracker.php:173-205`.
- **Scenario:** With a daily cap of one, two calls authorized before either is
  recorded both pass and both can incur provider costs. If inserts fail, subsequent
  calls also see no accepted usage. The in-flight limitation is already documented
  in the README; it matters if an application relies on the cap as a hard limit.
- **Proposed fix:** For hard caps, reserve capacity atomically per applicable day
  and actor/total at authorization, fail closed on reservation errors, and
  settle/release or expire reservations safely. Explicitly retain best-effort
  semantics if atomic enforcement is not intended.
- **Evidence:** Code inspection; deterministic overlapping-authorization regression
  case in `tests/Feature/AuditStorageTest.php` was not run.

### Medium — Token columns cannot hold valid PHP integer counts

- **Location:** `database/migrations/2026_12_25_000000_create_model_calls_table.php:27-30`,
  `src/Tracker.php:203-205`.
- **Scenario:** A count of 2,147,483,648 fits in a 64-bit PHP integer but PostgreSQL
  rejects it for an `integer` column; the caught insert error leaves no call row.
  MySQL's signed `integer` has the same limit. SQLite does not enforce that width.
- **Proposed fix:** Migrate token columns to an appropriate wider type, validate
  bounds and preserve an actionable record when inputs cannot be represented.
- **Evidence:** PostgreSQL 16 rejected the value in an integer cast. Regression case:
  `tests/Feature/AuditStorageTest.php` (skips SQLite).

### Medium — Aggregate money overflow fails or silently truncates

- **Location:** `src/Reports/UsageReport.php:120-122`,
  `src/Reports/UsageReport.php:138-141`.
- **Scenario:** Two individually representable costs, `PHP_INT_MAX` and 1, exceed
  the report's integer range. SQLite's integer `SUM` fails; PostgreSQL returns a
  wider numeric value which the PHP integer cast clamps to `PHP_INT_MAX`, reporting
  the wrong total. Other aggregate expressions also need range checks.
- **Proposed fix:** Define and enforce aggregate bounds, using exact arithmetic
  and an explicit overflow result/error rather than float conversion or truncation.
- **Evidence:** SQLite integer `SUM` failed, PostgreSQL returned the wider sum,
  and PHP 8.4 clamped its string-to-int cast. Regression case:
  `tests/Feature/AuditStorageTest.php`.

### Low — Provider token values are silently coerced

- **Location:** `src/Usage/ReadsResponses.php:30-32`,
  `src/Usage/OpenAiUsage.php:24-33`.
- **Scenario:** An OpenAI response containing `"1.9"` input tokens is accepted
  as one token; an out-of-range numeric string is clamped. This can understate or
  corrupt usage and cost instead of reporting malformed data.
- **Proposed fix:** Parse only nonnegative, integral, in-range token values;
  reject malformed responses without silently rounding.
- **Evidence:** Both coercions reproduced on PHP 8.4. Regression case:
  `tests/Unit/AuditMoneyTest.php`.

## Scope and trust boundaries

- No SQL injection, unsafe deserialization or cross-owner posting was established
  in this review. Model/actor authorization belongs to the host application:
  `UsageRequest` accepts models supplied by its caller. The package has no ledger,
  accounts, postings, markups, holds, hash chain or FX conversion; those ledger
  and bridge checks are not applicable here.
- Table names and container classes come from trusted application config. Treat
  config as privileged; container resolution happens before interface validation
  (`src/AiCostTrackerServiceProvider.php:19-23`,
  `src/Reconciliation/Reconciler.php:75-83`,
  `src/Tracker.php:224-235`). Commands have no package-level authentication; the
  host must restrict who may invoke Artisan or register event listeners.
- Admin keys are passed in HTTP headers; exceptions are reported and reconciliation
  includes exception messages (`src/Reconciliation/Reconciler.php:40-45`). Avoid
  putting secrets in gate references or exception messages, and protect logs and
  command output. No unconditional secret disclosure was established.
- Price inputs are integer nanos per token; representable costs require no rounding.
  Reports and provider reconciliation require separate bounds and precision checks.
  Gate retries may overlap (`src/Tracker.php:113-134`); the contract requires
  idempotence by authorization ID, which must be atomic in each custom gate.

## Verification

The new tests deliberately express desired behavior and are expected to fail until
the findings are fixed. PHP 8.4 direct reproductions and syntax checks ran; the
Pest suite, lint and static analysis could not run because Composer could not
authenticate to GitHub while downloading dependencies. PostgreSQL 16 was available
for the isolated numeric check; MySQL and SQLite package suites were not run.
The existing CI matrix covers SQLite, MySQL and PostgreSQL on PHP 8.4 and 8.5,
but the audit PR's CI was awaiting approval at review time. No concurrency test was
run against a database server.
