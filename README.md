# Laravel AI cost tracker: token usage, prices and caps

[![CI](https://github.com/ikidnapmyself/laravel-ai-cost-tracker/actions/workflows/ci.yml/badge.svg)](https://github.com/ikidnapmyself/laravel-ai-cost-tracker/actions/workflows/ci.yml)
[![PHP 8.4+](https://img.shields.io/badge/php-8.4%2B-777bb4)](composer.json)
[![Laravel 13](https://img.shields.io/badge/laravel-13-ff2d20)](composer.json)
[![MIT License](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

**[See it work on the website →](https://ikidnapmyself.github.io/laravel-ai-cost-tracker/)** Watch one day of priced, capped and reconciled calls, or make some yourself in the browser.

Records every AI model call your Laravel app makes, prices its token usage from a price table you keep in config, caps how many calls can be made, and reconciles the recorded tokens against the usage report of the provider.

- **Every outcome is recorded.** Accepted, rejected and failed calls each get a row, because the provider bills a reply you couldn't use too. Recording never fails the caller: an error while recording is reported and the call goes on.
- **List prices, in the provider's currency.** Prices are integers in nanos of a currency per token, per provider and model. There's no default currency and no conversion. A call to a model without a price is still recorded and flagged as unpriced.
- **Prompt cache aware.** Uncached input, cache reads, cache writes and output are priced separately.
- **Caps.** The default gate refuses calls past a daily cap per actor or in total.
- **A gate you can replace.** Every call is authorized before it's made, then settled or voided. Swap in your own `UsageGate` to reserve credit, charge users or apply your own limits.
- **Reconciliation.** With an admin key, recorded tokens are compared with the OpenAI and Anthropic usage reports, day by day.

Costs here are estimates at list price. The provider's invoice is the truth. Discounts, taxes, batch pricing and tiered rates aren't modelled.

## Requirements

- PHP 8.4 or later
- Laravel 13
- SQLite, MySQL 8 or PostgreSQL

## Quick start

```bash
composer require ikidnapmyself/laravel-ai-cost-tracker
php artisan vendor:publish --tag=ai-cost-tracker-config
php artisan migrate
```

Add a price to `config/ai-cost-tracker.php`. Prices are in nanos of the currency per token, so $3 per million tokens is `3_000`. These are example prices: use your provider's current price list.

```php
'prices' => [
    'anthropic' => [
        'claude-sonnet-4-5' => ['currency' => 'USD', 'input' => 3_000, 'output' => 15_000, 'cache_read' => 300, 'cache_write' => 3_750],
    ],
],
```

Record a call. The subject is the model the call is for, and the actor is who asked for it. Both are stored as polymorphic relations, and the actor is optional.

```php
use App\Models\User;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Tracker;
use Ikidnapmyself\AiCostTracker\UsageRequest;

$user = User::factory()->create();
$tracker = app(Tracker::class);

$authorization = $tracker->authorize(new UsageRequest('anthropic', 'claude-sonnet-4-5', subject: $user, actor: $user));

// Call the provider here.

$call = $tracker->settle($authorization, new TokenUsage(inputTokens: 1_200, outputTokens: 300));

$call->cost_nanos; // 8100000, which is $0.0081
```

## Tracking a call

`track()` authorizes, runs your call, reads the usage from its response and settles it. If the call throws, it's recorded as failed and the exception is rethrown.

```php
use Illuminate\Support\Facades\Http;

$reply = app(Tracker::class)->track(
    new UsageRequest('anthropic', 'claude-sonnet-4-5', subject: $document, actor: $user),
    fn () => Http::withHeaders(['x-api-key' => config('services.anthropic.key'), 'anthropic-version' => '2023-06-01'])
        ->post('https://api.anthropic.com/v1/messages', [
            'model' => 'claude-sonnet-4-5',
            'max_tokens' => 1024,
            'messages' => [['role' => 'user', 'content' => 'Summarize this document.']],
        ])
        ->throw()
        ->json(),
);
```

The usage is read by the `UsageSource` configured for the provider in `usage_sources`. The package ships sources for OpenAI (Chat Completions and Responses), Anthropic (Messages) and Gemini replies, given as an array, a JSON string or an HTTP response. Pass one as the third argument to `track()`, or write your own by implementing `UsageSource`.

### With laravel/ai

The default sources read raw provider replies. If you call models through `laravel/ai`, point every provider you use at `LaravelAiUsage`, which reads the usage on its responses:

```php
use Ikidnapmyself\AiCostTracker\Usage\LaravelAiUsage;

'usage_sources' => [
    'openai' => LaravelAiUsage::class,
    'anthropic' => LaravelAiUsage::class,
    'gemini' => LaravelAiUsage::class,
],
```

Without this, `track()` records the call with no tokens and no cost.

## One piece of work, several calls

A retry, a fallback model or a second pass are separate calls, and each gets its own row. Make the piece of work the subject of each request, so its calls stay together. `ModelCall::query()->forSubject($work)` finds all of them, and a gate can charge once per subject instead of once per call.

```php
$request = new UsageRequest('anthropic', 'claude-sonnet-4-5', subject: $summary, actor: $user);

ModelCall::query()->forSubject($summary)->sum('cost_nanos');
```

## Rejected replies

When the provider replies but you can't use the reply, void the call as rejected with the tokens it billed, then try again. Rejected and failed calls don't count against the caps.

```php
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Usage\AnthropicUsage;

$authorization = $tracker->authorize($request);
$reply = $send();
$usage = (new AnthropicUsage)->usage($reply);

if (json_decode($reply['content'][0]['text'] ?? '', true) === null) {
    $tracker->void($authorization, $usage, ModelCallOutcome::Rejected);
    // Try again with a new authorization.
} else {
    $tracker->settle($authorization, $usage);
}
```

`settle()` and `void()` take the call's duration in milliseconds as an optional last argument. Without it, the time since authorization is recorded.

## Caps

The default gate, `CapOnlyGate`, counts settled calls per day in the app's timezone and charges nobody.

```php
'caps' => [
    'daily_per_actor' => 100,
    'daily_total' => 5_000,
],
```

A refused call throws `UsageRefused` before anything is sent to the provider. It carries the `limit` and how many calls were `used`. `CapOnlyGate::left($actor)` tells you how many calls an actor has left today.

The count is read when a call is authorized, so calls authorized at the same moment can each take the last free slot.

## Your own gate

A gate decides whether a call may be made and what happens once it's done. The tracker records every call itself, then hands the record to the gate.

```php
use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\UsageRequest;

final class CreditGate implements UsageGate
{
    public function authorize(UsageRequest $request): Authorization
    {
        // Throw UsageRefused to refuse. Keep a reference, such as a reservation id, to find it again later.
        return new Authorization($request, reference: $reservationId);
    }

    public function settle(Authorization $authorization, ModelCall $call): void
    {
        // Charge for $call->cost_nanos in $call->currency, keyed on $authorization->id, and release $authorization->reference.
    }

    public function void(Authorization $authorization, ModelCall $call): void
    {
        // Release $authorization->reference.
    }
}
```

Set it as `gate` in the config.

### Charging exactly once

Every `Authorization` gets a UUID when it's created, and the call's record takes the same id. Key a charge or a release on `$authorization->id`. It exists before the call is made, and it's on the record that `settle` and `void` get, even when recording failed and the record is unsaved.

### What may throw

Only `authorize` may throw. Its exception reaches the caller before anything is sent to the provider.

By the time `settle` or `void` runs, the provider has answered and billed. The tracker never lets an exception from either one reach the caller, so the reply is never lost. Instead it:

- reports the exception,
- keeps `settlement_failed_at` set on the record,
- dispatches `Ikidnapmyself\AiCostTracker\Events\SettlementFailed` with the authorization, the record and the exception.

The record is inserted with `settlement_failed_at` already set, and the mark is cleared once the gate succeeds. A process that dies between the insert and the gate leaves a marked call, not a lost one.

`Tracker::retry($call)` runs the gate again for a marked call with the same id and reference, and clears the mark when it succeeds. A retry may call the gate again, so a gate that keys on the authorization id charges once. To retry every marked call, run the command, for example on a schedule:

```php
Schedule::command('ai-cost-tracker:retry-settlements')->everyFifteenMinutes();
```

It retries each marked call, names any whose subject no longer exists, and fails while any call is still failing. It skips calls marked in the last 60 seconds; change that with `--min-age=<seconds>`. Initial settlement and retries hold a database lock on the call until the gate finishes and the mark is updated. A retry waits for an in-flight settlement or reports a lock failure, and checks the mark again after acquiring the lock, even if the call is older than the minimum age. SQLite locks out other writers during this time. Inside an existing transaction, the record and lock are subject to that transaction. A crash releases the lock, but a gate may have completed before the mark was cleared, so the gate must still be idempotent.

When recording failed too, there's no row to mark or retry, and the event is the only trace. A gate that charges should listen for `SettlementFailed` and keep what it needs from `$event->authorization` and `$event->call`, which are unsaved but carry the id, tokens and cost.

### Wrapping another gate

A gate can wrap another one, such as `CapOnlyGate`, without that gate being the configured one. Resolve the inner gate from the container. `withReference()` adds your reference and keeps the id:

```php
use Ikidnapmyself\AiCostTracker\Gates\CapOnlyGate;

final class CreditGate implements UsageGate
{
    public function __construct(private CapOnlyGate $caps) {}

    public function authorize(UsageRequest $request): Authorization
    {
        $authorization = $this->caps->authorize($request);

        return $authorization->withReference($this->reserve($authorization->id));
    }

    // settle() and void() call $this->caps first, then charge or release.
}
```

## Reports

`UsageReport` sums the recorded calls between two days, both included:

- `byModel($from, $to)`: calls, outcomes, tokens, cost, the cost of calls that weren't settled, prompt cache hit rate and savings, wasted tokens, and average and 95th percentile latency, per provider, model and currency.
- `byDay($from, $to)`: the same totals per day.
- `dailyHitRate($from, $to)`: the share of input tokens read from the prompt cache, per day.

Each report lists its unpriced models. `ModelCall::query()->unpriced()` finds the unpriced calls themselves.

A priced call keeps `cost_nanos` null when its usage can't be priced: a negative token count, or a cost too large for a 64-bit integer. The exception is reported and the call is still recorded with its tokens.

Money stays in nanos of the provider's currency, and every row and report row carries its `currency`. Converting to the currency you show is up to your app, with its own rates. A billion nanos is one unit, so `$call->cost_nanos / 1e9 * $rate` is the cost in your currency.

## Reconciliation

Set an admin key, and the tokens you recorded for a UTC day are compared with the provider's own usage report. An API key id limits the report to the key your app calls with. Without it, the whole organization's usage is read.

```dotenv
OPENAI_ADMIN_KEY=
OPENAI_API_KEY_ID=
ANTHROPIC_ADMIN_KEY=
ANTHROPIC_API_KEY_ID=
```

```bash
php artisan ai-cost-tracker:reconcile            # yesterday
php artisan ai-cost-tracker:reconcile 2026-12-24
```

A model whose input or output tokens differ by more than 2%, or 1,000 tokens, whichever is more, is reported, and the command fails. Both are set under `reconcile` in the config. A provider without an admin key is skipped and the output says so. With no admin key at all, reconciliation is skipped and the command succeeds. To run it every day:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('ai-cost-tracker:reconcile')->dailyAt('06:00');
```

`Reconciler::day($day)` returns the same result as an object. Every run, from the command or from code, also dispatches `UsageReconciled` with that result, whether it passed, failed or was skipped. Listen for it to send an alert, for example when a missing admin key means nothing was checked:

```php
use Ikidnapmyself\AiCostTracker\Events\UsageReconciled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

Event::listen(function (UsageReconciled $event): void {
    $result = $event->reconciliation;

    if (! $result->passed()) {
        Log::warning("AI usage {$result->status->value} for {$result->day->toDateString()}", [...$result->findings, ...$result->skipped]);
    }
});
```

A provider skipped while another one was checked is listed in `skipped`, and the status can still be passed. An exception from a listener is reported and doesn't change the result.

Add a provider by implementing `ProviderBilling` and listing it under `billing.drivers`.

## Configuration

| Key | Default | |
| --- | --- | --- |
| `database.connection`, `database.table` | app default, `model_calls` | Where calls are stored. |
| `gate` | `CapOnlyGate::class` | The `UsageGate` every call goes through. |
| `caps.daily_per_actor`, `caps.daily_total` | `null` | Settled calls per day. `null` is no cap. |
| `prices` | `[]` | Nanos per token, keyed by provider and model. `cache_read` and `cache_write` fall back to `input`. |
| `usage_sources` | OpenAI, Anthropic, Gemini | The `UsageSource` `track()` uses per provider. |
| `billing` | OpenAI and Anthropic drivers | Admin keys and API key ids for reconciliation. |
| `reconcile.tolerance`, `reconcile.min_tokens` | `0.02`, `1000` | How far recorded and reported tokens may drift. |

The `subject_id` and `actor_id` columns are strings, so integer, UUID and ULID keys all fit. Publish the migration with `--tag=ai-cost-tracker-migrations` to change it.

## Moving existing rows

If your app already records model calls in a table of its own, keep it, and give this package another table:

```php
'database' => [
    'connection' => env('AI_COST_TRACKER_DB_CONNECTION'),
    'table' => 'ai_model_calls',
],
```

Run `php artisan migrate`, then copy the old rows with one `INSERT ... SELECT`, or in chunks for a large table. Map them like this:

| This package | From your rows |
| --- | --- |
| `id` | A new UUID. |
| `subject_type`, `subject_id` | The piece of work the call was for, such as a request or document. Use its morph class and its key as a string. |
| `actor_type`, `actor_id` | Who asked, such as the user's morph class and key. `null` when no one did. |
| `outcome` | `accepted`, `rejected` or `failed`. A row that was billed or charged to the user is `accepted`. |
| tokens, `currency`, `*_nanos`, `cost_nanos` | Copy them as they are, in the provider's currency. Leave the price columns `null` if you didn't store them. |
| `duration_ms`, `created_at` | Copy them. Use `0` for an unknown duration. |
| `reference`, `settlement_failed_at` | `null`. |

`UsageReport` then gives the cache hit rate, savings, wasted tokens and latency over the old and the new rows together. Drop the old table once you've checked the totals.

## Testing

```bash
composer test
composer lint
composer analyse
```

The tests run on SQLite by default. Set `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` to run them on MySQL or PostgreSQL. Provider HTTP calls are faked.

## License

MIT. See [LICENSE](LICENSE).
