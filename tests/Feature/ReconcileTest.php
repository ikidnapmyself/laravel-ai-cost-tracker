<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiCostTracker\Billing\AnthropicBilling;
use Ikidnapmyself\AiCostTracker\Billing\OpenAiBilling;
use Ikidnapmyself\AiCostTracker\Events\UsageReconciled;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Reconciliation\Reconciler;
use Ikidnapmyself\AiCostTracker\Reconciliation\Reconciliation;
use Ikidnapmyself\AiCostTracker\Reconciliation\ReconciliationStatus;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

function reconcile(string $day = '2026-10-16'): Reconciliation
{
    return app(Reconciler::class)->day(CarbonImmutable::parse($day, 'UTC'));
}

/**
 * @param  list<array<string, mixed>>  $results
 * @return array<string, mixed>
 */
function anthropicPage(array $results, ?string $next = null): array
{
    return ['data' => [['starting_at' => '2026-10-16T00:00:00Z', 'ending_at' => '2026-10-17T00:00:00Z', 'results' => $results]], 'has_more' => $next !== null, 'next_page' => $next];
}

/**
 * @return array<string, mixed>
 */
function anthropicResult(int $uncached, int $output, int $cacheRead = 0, string $model = 'claude-test-1.5'): array
{
    return ['model' => $model, 'uncached_input_tokens' => $uncached, 'cache_read_input_tokens' => $cacheRead, 'cache_creation' => ['ephemeral_5m_input_tokens' => 0, 'ephemeral_1h_input_tokens' => 0], 'output_tokens' => $output];
}

/**
 * @param  list<array<string, mixed>>  $results
 * @return array<string, mixed>
 */
function openAiPage(array $results, ?string $next = null): array
{
    return ['object' => 'page', 'data' => [['object' => 'bucket', 'start_time' => 1_792_108_800, 'end_time' => 1_792_195_200, 'results' => $results]], 'has_more' => $next !== null, 'next_page' => $next];
}

/**
 * @return array<string, mixed>
 */
function openAiResult(int $input, int $output, int $cached = 0, string $model = 'gpt-test'): array
{
    return ['object' => 'organization.usage.completions.result', 'model' => $model, 'input_tokens' => $input, 'input_cached_tokens' => $cached, 'output_tokens' => $output, 'num_model_requests' => 3];
}

it('skips reconciliation without an admin key and says so', function () {
    Http::preventStrayRequests();

    $result = reconcile();

    expect($result->status)->toBe(ReconciliationStatus::Skipped)
        ->and($result->findings)->toBe([])
        ->and($result->skipped)->toBe([
            "openai: no admin key, so its usage report wasn't read.",
            "anthropic: no admin key, so its usage report wasn't read.",
        ]);
});

it('says so on the command line and succeeds when skipped', function () {
    Http::preventStrayRequests();

    $this->artisan('ai-cost-tracker:reconcile', ['date' => '2026-10-16'])
        ->expectsOutputToContain('Reconciliation skipped for 2026-10-16: no provider has an admin key.')
        ->assertSuccessful();
});

it('compares recorded Anthropic tokens with its report across pages', function (int $billedOutput, ReconciliationStatus $status) {
    config(['ai-cost-tracker.billing.anthropic.admin_key' => 'sk-ant-admin-test', 'ai-cost-tracker.billing.anthropic.api_key_id' => 'apikey_app']);
    calls()->count(2)->create(['input_tokens' => 50_000, 'output_tokens' => 50_000, 'created_at' => '2026-10-16 10:00:00']);
    calls()->create(['outcome' => ModelCallOutcome::Failed, 'input_tokens' => null, 'output_tokens' => null, 'created_at' => '2026-10-16 11:00:00']);
    calls()->create(['input_tokens' => 9_000_000, 'created_at' => '2026-10-17 00:00:00']);
    Http::fake([AnthropicBilling::URL.'*' => Http::sequence()
        ->push(anthropicPage([anthropicResult(60_000, $billedOutput, cacheRead: 20_000)], 'page_2'))
        ->push(anthropicPage([anthropicResult(20_000, 0)]))]);

    $result = reconcile();

    expect($result->status)->toBe($status)
        ->and($result->skipped)->toBe(["openai: no admin key, so its usage report wasn't read."]);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('x-api-key', 'sk-ant-admin-test')
        && str_contains(urldecode($request->url()), 'api_key_ids[0]=apikey_app')
        && str_contains($request->url(), 'starting_at=2026-10-16T00%3A00%3A00Z')
        && str_contains($request->url(), 'ending_at=2026-10-17T00%3A00%3A00Z'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'page=page_2'));
})->with([
    'within 2%' => [101_500, ReconciliationStatus::Passed],
    '3% apart' => [103_000, ReconciliationStatus::Failed],
]);

it('reads the whole organization when no API key id is set', function () {
    config(['ai-cost-tracker.billing.anthropic.admin_key' => 'sk-ant-admin-test']);
    Http::fake([AnthropicBilling::URL.'*' => Http::response(anthropicPage([]))]);

    expect(reconcile()->status)->toBe(ReconciliationStatus::Passed);
    Http::assertSent(fn (Request $request): bool => ! str_contains(urldecode($request->url()), 'api_key_ids'));
});

it('fails on a model only one side knows', function () {
    config(['ai-cost-tracker.billing.anthropic.admin_key' => 'sk-ant-admin-test']);
    Http::fake([AnthropicBilling::URL.'*' => Http::response(anthropicPage([anthropicResult(5_000, 2_000, model: 'claude-other')]))]);

    expect(reconcile()->findings)->toBe([
        'anthropic claude-other: recorded 0 input tokens, the provider reported 5000.',
        'anthropic claude-other: recorded 0 output tokens, the provider reported 2000.',
    ]);

    $this->artisan('ai-cost-tracker:reconcile', ['date' => '2026-10-16'])
        ->expectsOutputToContain('anthropic claude-other: recorded 0 input tokens')
        ->assertFailed();
});

it('compares recorded OpenAI tokens with its report across pages', function (int $billedOutput, ReconciliationStatus $status) {
    config(['ai-cost-tracker.billing.openai.admin_key' => 'sk-admin-test', 'ai-cost-tracker.billing.openai.api_key_id' => 'key_app']);
    calls()->count(2)->create(['provider' => 'openai', 'model' => 'gpt-test', 'input_tokens' => 50_000, 'cache_read_tokens' => 20_000, 'output_tokens' => 50_000, 'created_at' => '2026-10-16 10:00:00']);
    Http::fake([OpenAiBilling::URL.'*' => Http::sequence()
        ->push(openAiPage([openAiResult(80_000, $billedOutput, cached: 40_000)], 'page_2'))
        ->push(openAiPage([openAiResult(20_000, 0)]))]);

    expect(reconcile()->status)->toBe($status);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer sk-admin-test')
        && str_contains($request->url(), 'api_key_ids=key_app')
        && str_contains($request->url(), 'group_by=model')
        && str_contains($request->url(), 'start_time='.CarbonImmutable::parse('2026-10-16 00:00:00', 'UTC')->getTimestamp())
        && str_contains($request->url(), 'end_time='.CarbonImmutable::parse('2026-10-17 00:00:00', 'UTC')->getTimestamp()));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'page=page_2'));
})->with([
    'within 2%' => [101_500, ReconciliationStatus::Passed],
    '3% apart' => [103_000, ReconciliationStatus::Failed],
]);

it('fails on an OpenAI model only the report knows', function () {
    config(['ai-cost-tracker.billing.openai.admin_key' => 'sk-admin-test']);
    Http::fake([OpenAiBilling::URL.'*' => Http::response(openAiPage([openAiResult(5_000, 2_000, model: 'gpt-other')]))]);

    expect(reconcile()->findings)->toBe([
        'openai gpt-other: recorded 0 input tokens, the provider reported 5000.',
        'openai gpt-other: recorded 0 output tokens, the provider reported 2000.',
    ]);
});

it('fails when a report cannot be read', function () {
    config(['ai-cost-tracker.billing.openai.admin_key' => 'sk-admin-test']);
    Http::fake([OpenAiBilling::URL.'*' => Http::response(['error' => 'unauthorized'], 401)]);

    $result = reconcile();

    expect($result->status)->toBe(ReconciliationStatus::Failed)
        ->and($result->findings[0])->toStartWith("openai: the usage report couldn't be read:");
});

it('compares the UTC day when the app runs in another timezone', function () {
    config(['app.timezone' => 'Europe/Amsterdam', 'ai-cost-tracker.billing.anthropic.admin_key' => 'sk-ant-admin-test']);
    calls()->create(['input_tokens' => 50_000, 'output_tokens' => 0, 'created_at' => '2026-10-17 01:30:00']);
    calls()->create(['input_tokens' => 70_000, 'output_tokens' => 0, 'created_at' => '2026-10-17 02:30:00']);
    Http::fake([AnthropicBilling::URL.'*' => Http::response(anthropicPage([anthropicResult(50_000, 0)]))]);

    expect(reconcile()->status)->toBe(ReconciliationStatus::Passed);
});

it('dispatches the result once for every status', function (?string $adminKey, int $billed, ReconciliationStatus $status) {
    Event::fake([UsageReconciled::class]);
    config(['ai-cost-tracker.billing.anthropic.admin_key' => $adminKey]);
    Http::preventStrayRequests();
    Http::fake([AnthropicBilling::URL.'*' => Http::response(anthropicPage([anthropicResult($billed, 0)]))]);

    $result = reconcile();

    expect($result->status)->toBe($status);
    Event::assertDispatchedTimes(UsageReconciled::class, 1);
    Event::assertDispatched(UsageReconciled::class, fn (UsageReconciled $event): bool => $event->reconciliation === $result);
})->with([
    'passed' => ['sk-ant-admin-test', 0, ReconciliationStatus::Passed],
    'failed' => ['sk-ant-admin-test', 5_000, ReconciliationStatus::Failed],
    'skipped' => [null, 0, ReconciliationStatus::Skipped],
]);

it('reports a failing reconciliation listener and still returns the result', function () {
    Exceptions::fake();
    Event::listen(UsageReconciled::class, fn () => throw new DomainException('listener down'));

    expect(reconcile()->status)->toBe(ReconciliationStatus::Skipped);
    Exceptions::assertReported(DomainException::class);
});
