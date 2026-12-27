# Pre-0.1.0 security and money-correctness audit

Reviewed package source, migration, configuration, commands, events and existing tests. Findings are ranked by impact; they are not fixes. The new `Audit*Test.php` cases describe desired behavior and are intentionally failing until the corresponding issues are addressed. No public API is changed here.

## High

### H1. Duplicate settlement and retry can repeat gate side effects

**Locations:** `src/Tracker.php:47-50`, `src/Tracker.php:113-128`, `src/Tracker.php:173-205`, `src/Console/RetrySettlementsCommand.php:21-24`.

**Scenario:** Settle the same authorization twice: the second insert fails on the primary key, but `pass()` still invokes the gate with an unsaved call. Two retry workers can also select and process the same failed row. Gates are instructed to use the authorization ID as an idempotency key, but a non-idempotent gate can repeat a side effect; conflicting payloads for the same ID are not detected.

**Proposed fix:** Persist an atomic settlement state and claim work before invoking the gate; distinguish duplicate IDs from ordinary recording failures and reject conflicting payloads. Require durable idempotency at the gate/external-system boundary as well: a local lock alone cannot close a crash after a remote side effect. Regression: `tests/Feature/AuditConsistencyTest.php` (duplicate settlement). Concurrent workers and the crash window still need server-backed tests.

### H2. Settlement and its recovery record are not atomic

**Locations:** `src/Tracker.php:47-50`, `src/Tracker.php:139-151`, `src/Tracker.php:164-170`, `src/Tracker.php:202-205`.

**Scenario:** After the row is inserted, a process can die before the gate is called or before a thrown gate operation is marked failed. A caller's outer transaction can also roll back the inserted row after the gate has acted. A failed insert or a failed failure-marker write likewise leaves no retryable row. In each case the provider call or gate side effect can survive without durable recovery state.

**Proposed fix:** Design a durable state machine/outbox with a recovery process and explicit transaction boundaries; avoid performing irreversible external work before the state that drives recovery is durable. Preserve the documented non-throwing behavior and require idempotent gate operations. Regression: `tests/Feature/AuditConsistencyTest.php` (outer rollback). The hard-crash and failed-insert windows need fault-injection tests.

### H3. Cost overflow drops the call and passes an incomplete object to the gate

**Locations:** `src/Pricing/Price.php:54-59`, `src/Tracker.php:183-205`.

**Scenario:** Two input tokens at `PHP_INT_MAX` nanos each cause PHP integer arithmetic to promote to float; the `int` return raises `TypeError`. Since calculation happens while preparing the fill array, the catch skips the insert and the gate receives an unsaved, incompletely populated call. Addition of individually valid components can overflow too.

**Proposed fix:** Check each multiply and addition before performing it and represent an out-of-range amount explicitly. Record the outcome and usage even when cost cannot be represented, with an operational alert; never pass a rounded float as money. Regression: `tests/Feature/AuditConsistencyTest.php` (overflow).

### H4. Aggregate money values can overflow or narrow silently

**Locations:** `src/Reports/UsageReport.php:120-122`, `src/Reports/UsageReport.php:140-141`.

**Scenario:** Two individually valid rows with costs `PHP_INT_MAX` and `1` have a total outside the PHP integer range. SQLite can raise an integer-overflow error; PostgreSQL and MySQL can return a wider numeric sum that the `(int)` cast narrows. Cache-savings multiplication and aggregation have similar bounds issues.

**Proposed fix:** Define an exact supported range for aggregate values, use checked database/arithmetic operations and detect overflow before conversion; report an explicit failure rather than a wrong monetary total. Regression: `tests/Feature/AuditReportsTest.php` (wide SQL sum; SQLite skips because it already errors).

## Medium

### M1. Daily caps are not reservations

**Locations:** `src/Gates/CapOnlyGate.php:16-18`, `src/Gates/CapOnlyGate.php:24-38`.

**Scenario:** With one slot left, two calls authorize before either settles; both pass the count and can be billed by the provider. This is acknowledged by the class comment, but means the cap is best-effort, not a hard spend or request limit.

**Proposed fix:** Atomically reserve daily total and actor slots at authorization, release them on void and handle abandoned reservations. If best-effort is intentional, state the risk prominently instead. Regression: `tests/Feature/AuditConsistencyTest.php` (deterministic interleaving).

### M2. Invalid token counts produce invalid costs

**Locations:** `src/TokenUsage.php:15-24`, `src/Usage/ReadsResponses.php:30-32`, `src/Pricing/Price.php:54-59`.

**Scenario:** `TokenUsage(0, -2)` produces a negative cost at a positive output price. Cache reads plus writes can exceed total input and are still priced; the response parser also turns `"2.5"` into `2`. This affects direct calls and SDK responses.

**Proposed fix:** Validate nonnegative, integral, in-range token counts and the cache/input invariant before pricing, and reject malformed provider usage rather than truncate it. Preserve the call with usage marked unavailable when parsing fails. Regressions: `tests/Unit/AuditMoneyTest.php` (negative, cache total and fractional input).

### M3. Token columns cannot represent all accepted counts

**Locations:** `database/migrations/2026_12_25_000000_create_model_calls_table.php:27-30`, `src/Tracker.php:190-193`, `src/Tracker.php:203-205`.

**Scenario:** `2_147_483_648` input tokens fit a 64-bit PHP integer but exceed the signed 32-bit SQL `integer` columns on MySQL and PostgreSQL. The insert fails and tracking continues without a row; SQLite does not enforce that width.

**Proposed fix:** Use appropriately sized signed columns across supported databases and validate storage limits before insert. Regression: `tests/Feature/AuditConsistencyTest.php` (skips SQLite).

### M4. A retry can report success when its failure marker remains

**Locations:** `src/Tracker.php:132-136`, `src/Tracker.php:164-170`, `src/Console/RetrySettlementsCommand.php:21-24`.

**Scenario:** The gate succeeds but the database update clearing `settlement_failed_at` fails. `mark()` swallows the error, `retry()` returns true and the command counts it as settled; the persisted row remains eligible for repeated retries.

**Proposed fix:** Propagate marker-update success to `retry()`, report failure when it cannot be saved, and use durable idempotency even if a gate succeeded before the marker update. Regression: `tests/Feature/AuditConsistencyTest.php` (failed marker update).

### M5. Provider error bodies and exception details can escape

**Locations:** `src/Billing/OpenAiBilling.php:46-50`, `src/Billing/AnthropicBilling.php:46-50`, `src/Reconciliation/Reconciler.php:40-45`, `src/Console/ReconcileCommand.php:26-27`, `src/Tracker.php:147-155`.

**Scenario:** An HTTP failure whose response body echoes a key or other sensitive material becomes an exception message; reconciliation reports the exception and places the message in its result, which the command prints. Settlement exceptions are also reported and delivered in the event. Actual disclosure depends on the provider, gate and host logging/listener configuration.

**Proposed fix:** Emit sanitized, bounded diagnostics to logs and command output, never raw provider bodies or credentials; document event access and sanitize exceptions before exposing them. Regression: `tests/Feature/AuditReportsTest.php` (synthetic response body).

### M6. Hit-rate arithmetic overflows

**Locations:** `src/Reports/UsageReport.php:171-173`.

**Scenario:** A sufficiently large aggregate cache-read count overflows at `cacheRead * 10_000` before `intdiv()`, causing a type error instead of a report. This is a token ratio, not a monetary amount.

**Proposed fix:** Compute basis points using checked or quotient/remainder integer arithmetic and state the rounding direction. Regression: `tests/Unit/AuditMoneyTest.php` (integer maximum).

### M7. Invalid cap configuration is silently coerced

**Locations:** `src/Gates/CapOnlyGate.php:48-52`.

**Scenario:** A configured `1.5` cap becomes `1`, and a negative cap refuses all calls instead of surfacing a configuration error. Zero is a valid explicit deny-all limit.

**Proposed fix:** Validate nonnegative integer caps at configuration use, with a clear error for invalid values. Regression: `tests/Feature/AuditConsistencyTest.php` (fractional cap).

### M8. Reconciliation can pass with missing usage

**Locations:** `src/Reconciliation/Reconciler.php:49-66`, `src/Reconciliation/Reconciler.php:95-103`.

**Scenario:** A recorded OpenAI call has null input and output usage and the provider report is empty or reports zero. The SQL sums coalesce the missing counts to zero, so reconciliation reports a match even though there is no recorded usage to compare.

**Proposed fix:** Count missing usage separately and report an incomplete reconciliation rather than treating unknown counts as zero. Regression: `tests/Feature/AuditReportsTest.php`.

## Low

### L1. Currency validation checks shape, not membership

**Locations:** `src/Pricing/Price.php:20-21`.

**Scenario:** `ZZZ` is accepted despite the exception describing an ISO 4217 code, so a misconfiguration can label amounts with an unassigned currency.

**Proposed fix:** Validate against a maintained set of supported currency codes, or explicitly document that only the three-letter format is checked. Regression: `tests/Unit/AuditMoneyTest.php`.

### L2. Currency-specific report rows share latency percentiles

**Locations:** `src/Reports/UsageReport.php:34-35`, `src/Reports/UsageReport.php:50`, `src/Reports/UsageReport.php:148-153`.

**Scenario:** A model has a 100 ms USD call and a 10,000 ms EUR call. Each currency row's average is currency-specific, but both p95 values use the combined durations.

**Proposed fix:** Include currency in the duration grouping and key, or explicitly make all latency statistics model-wide. Regression: `tests/Feature/AuditReportsTest.php`.

## Scope and remaining risks

- Prices configured through `Price::fromArray()` require integer nanos and reject negative prices. Costs are sums of integer nanos per token, with no fractional-token rounding or FX conversion; overflow is not checked (H3/H4). There is no markup implementation in this package.
- Reconciliation uses floating-point tolerance (`config/ai-cost-tracker.php:79-81`, `src/Reconciliation/Reconciler.php:107-109`) for **token comparisons**, not a monetary path. Boundary precision and overflow should be specified and tested; latency percentile also uses float arithmetic (`src/Reports/UsageReport.php:181-187`).
- No package routes, account balances, transfers, or user-facing authorization policies were found. Callers supply subject and actor models (`src/UsageRequest.php:17-23`), and model attributes are fillable (`src/Models/ModelCall.php:50-54`); applications must authorize those models and must not expose arbitrary model creation, retry commands, or events to untrusted users. The package does not enforce tenant ownership. `retry()` is callable for any persisted row, not only a marked failure (`src/Tracker.php:113-128`).
- Query values are bound and the reviewed raw report expressions are static. Table and driver/source class names are trusted application configuration, not request parameters; resolving configured classes executes container construction before interface checks. Protect configuration from untrusted modification. No unsafe deserialization was found in the reviewed package code.
- Reconciliation compares provider token reports, not provider cost/invoice data; a passing result does not verify currency or money totals. Missing usage can also conceal incomplete comparisons (M8).
- No concurrency tests were present in the checkout. The cap interleaving test is deterministic, not a substitute for real concurrent MySQL/PostgreSQL worker and crash-recovery tests.

## Verification

PHP 8.4 directly reproduced negative cost, fractional-token truncation, acceptance of excess cache tokens and `ZZZ`, and a `TypeError` on cost overflow. New tests passed `php -l`.

The SQLite, MySQL and PostgreSQL Pest suites were attempted but could not start: the checkout has no installed dependencies, and Composer installation failed because GitHub package downloads returned HTTP 403. Consequently the new Pest tests and lint/static-analysis tools were not executed here, and server-specific outcomes remain unverified locally. CI on the previous main commit passed all three databases on PHP 8.4 and 8.5; that is not a result for these changes. The current PR's initial CI run required approval and had no jobs.
