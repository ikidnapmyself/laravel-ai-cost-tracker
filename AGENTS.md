# laravel-ai-cost-tracker

Composer package `ikidnapmyself/laravel-ai-cost-tracker`, MIT. Records every AI model call, prices it, caps usage and reconciles it against what the provider says it billed.

## What this package is

- One of three sibling packages, each in its own repo under `ikidnapmyself`:
  - `laravel-double-entry-ledger`: the ledger. It has no AI dependency.
  - `laravel-ai-cost-tracker`: this one. It has no ledger dependency.
  - `laravel-ai-billing`: the bridge. It requires both and charges end users through ledger holds and postings.
- The siblings are cloned next to each other under `~/Projects/`. During development, require them with Composer `path` repositories, never with copied code.
- This package must not reference ledgers, wallets or any app concept.

## Decisions already made

- **The `UsageGate` contract** has three steps: `authorize` before a call, `settle` after a successful call, `void` after a failed one. This package ships `CapOnlyGate` as the default, which enforces caps and charges nobody. The bridge supplies a ledger-backed implementation. The contract is public API, so any change to it is a semver major.
- **`UsageSource`** turns an SDK response into token counts: input, output, cache read and cache write.
- **`ProviderBilling`** drivers read the provider's own usage and cost APIs, starting with OpenAI and Anthropic. They use a separate admin key that's optional. Without one, reconciliation is skipped and says so.
- **Prices** come from a price table in config, per provider and model, in the provider's currency. There's no default currency and no FX conversion in this package. A call with no price is recorded and flagged as unpriced, never dropped.
- Every outcome is recorded (accepted, rejected, failed), because the provider bills a rejected reply too. Recording never fails the caller.

## Wording

- Say what it does: tracks, prices, caps, reconciles. Don't promise exact invoices. The provider's invoice is the truth.
- Packagist keywords and GitHub topics live in `composer.json` and the repo settings. Keep them in step.
- The site in `docs/` is the homepage. It may link the sibling packages. The package code may not.
- The README's first heading repeats the search phrase, for example: "Laravel AI cost tracker: token usage, prices and caps".

## Stack and checks

- PHP ^8.4, Laravel 13 (`illuminate/*`). Tests use Pest and Orchestra Testbench. Provider HTTP calls are faked in tests.
- CI runs the tests on SQLite, MySQL and PostgreSQL.
- Follow semver strictly. `laravel-ai-billing` pins this package by version. This package is released first.

## Git

- Work on `feat/…` or `fix/…` branches and open PRs with `gh pr create`. Never push to `main`, and never merge without the owner's go-ahead.
