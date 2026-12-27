<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiCostTracker\Billing\OpenAiBilling;
use Ikidnapmyself\AiCostTracker\Reconciliation\Reconciler;
use Ikidnapmyself\AiCostTracker\Reconciliation\ReconciliationStatus;
use Ikidnapmyself\AiCostTracker\Reports\UsageReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

it('does not expose provider error bodies in reconciliation findings', function () {
    Exceptions::fake();
    config(['ai-cost-tracker.billing.openai.admin_key' => 'test-key']);
    Http::fake([OpenAiBilling::URL.'*' => Http::response(['error' => 'confidential-marker'], 401)]);

    $result = app(Reconciler::class)->day(CarbonImmutable::parse('2026-10-16', 'UTC'));

    expect(implode(' ', $result->findings))->not->toContain('confidential-marker');
});

it('does not pass reconciliation when recorded usage is missing', function () {
    config(['ai-cost-tracker.billing.openai.admin_key' => 'test-key']);
    calls()->create([
        'provider' => 'openai',
        'model' => 'gpt-test',
        'input_tokens' => null,
        'output_tokens' => null,
        'created_at' => '2026-10-16 10:00:00',
    ]);
    Http::fake([OpenAiBilling::URL.'*' => Http::response(['data' => [], 'has_more' => false])]);

    $result = app(Reconciler::class)->day(CarbonImmutable::parse('2026-10-16', 'UTC'));

    expect($result->status)->toBe(ReconciliationStatus::Failed);
});

it('computes latency percentiles separately for each currency row', function () {
    $day = CarbonImmutable::today();
    calls()->create(['currency' => 'USD', 'duration_ms' => 100, 'created_at' => $day]);
    calls()->create(['currency' => 'EUR', 'duration_ms' => 10_000, 'created_at' => $day]);

    $rows = collect(app(UsageReport::class)->byModel($day, $day)['models'])->keyBy('currency');

    expect($rows['USD']['p95_ms'])->toBe(100)
        ->and($rows['EUR']['p95_ms'])->toBe(10_000);
});

it('rejects a cost total beyond the integer range instead of silently narrowing it', function () {
    if (DB::getDriverName() === 'sqlite') {
        test()->markTestSkipped('SQLite raises a database error for this overflowing integer sum.');
    }

    $day = CarbonImmutable::today();
    calls()->create(['cost_nanos' => PHP_INT_MAX, 'created_at' => $day]);
    calls()->create(['cost_nanos' => 1, 'created_at' => $day]);

    expect(fn () => app(UsageReport::class)->byModel($day, $day, latency: false))
        ->toThrow(OverflowException::class);
});
