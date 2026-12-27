<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\Reports\UsageReport;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Tracker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

it('records token counts beyond the signed 32-bit range', function () {
    if (DB::getDriverName() === 'sqlite') {
        $this->markTestSkipped('SQLite does not enforce the integer column width.');
    }

    Exceptions::fake();
    $tracker = app(Tracker::class);
    $call = $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(2_147_483_648, 0));

    expect($call)->not->toBeNull()
        ->and(ModelCall::query()->sole()->input_tokens)->toBe(2_147_483_648);
});

it('retains the usage record when a price calculation overflows', function () {
    Exceptions::fake();
    config(['ai-cost-tracker.prices.anthropic' => [
        'claude-test-1.5' => ['currency' => 'USD', 'input' => PHP_INT_MAX, 'output' => 1],
    ]]);
    $tracker = app(Tracker::class);
    $call = $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(2, 0));

    expect($call)->not->toBeNull()
        ->and(ModelCall::query()->sole()->input_tokens)->toBe(2);
});

it('reserves the last cap slot before the provider call completes', function () {
    config(['ai-cost-tracker.caps.daily_total' => 1]);
    $tracker = app(Tracker::class);
    $tracker->authorize(usageRequest());

    expect(fn () => $tracker->authorize(usageRequest()))->toThrow(UsageRefused::class);
});

it('signals when aggregate cost exceeds the supported integer range', function () {
    calls()->create(['cost_nanos' => PHP_INT_MAX]);
    calls()->create(['cost_nanos' => 1]);
    $day = CarbonImmutable::now();

    expect(fn () => app(UsageReport::class)->byModel($day, $day))
        ->toThrow(OverflowException::class);
});
