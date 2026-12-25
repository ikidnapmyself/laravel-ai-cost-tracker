# Changelog

All notable changes to this package are listed here. It follows [Semantic Versioning](https://semver.org).

## 0.1.0 - unreleased

First release, extracted from the AI cost tracking of an existing Laravel app.

- `Tracker` records every model call (accepted, rejected or failed) with its tokens, list prices and cost. Recording never fails the caller, inside a transaction too.
- `UsageGate` contract with `authorize`, `settle` and `void`, and `CapOnlyGate` as the default, with daily caps per actor and in total.
- A price table per provider and model in nanos of the provider's currency, with separate prompt-cache prices. Unpriced calls are recorded and flagged.
- `UsageSource` readers for OpenAI, Anthropic, Gemini and laravel/ai responses.
- `ProviderBilling` drivers for the OpenAI and Anthropic usage reports, and `ai-cost-tracker:reconcile` to compare them with recorded tokens. Without an admin key, reconciliation is skipped and says so.
- `UsageReport` for cost, outcomes, prompt-cache savings and latency per model or per day.
- Polymorphic subject and optional polymorphic actor, with string keys for integer, UUID and ULID models.
- A configurable connection and table name, and a documented mapping for moving rows from an app's own table.
- Every `Authorization` has a UUID from the start, and the call's record takes it as its id, so a gate can charge exactly once even when recording fails.
- Only `authorize` may throw. When the gate throws in `settle` or `void`, the reply still reaches the caller: the exception is reported, the record gets `settlement_failed_at`, `SettlementFailed` is dispatched, and `Tracker::retry()` runs the gate again.
- `Authorization::withReference()` and a constructor-injectable `CapOnlyGate`, so a gate can wrap another.
- `ModelCall::forSubject()` groups the calls behind one piece of work.
- `ai-cost-tracker:retry-settlements` retries every call marked with `settlement_failed_at`.
