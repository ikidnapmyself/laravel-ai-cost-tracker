<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Reports\UsageReport;

function usageReport(): UsageReport
{
    return app(UsageReport::class);
}

it('reports calls, outcomes, cache savings and latency per model', function () {
    calls()->create(['input_tokens' => 1_000, 'output_tokens' => 200, 'cache_read_tokens' => 500, 'cache_write_tokens' => 100, 'cost_nanos' => 3_000_000, 'duration_ms' => 1_000]);
    calls()->create(['outcome' => ModelCallOutcome::Rejected, 'input_tokens' => 1_000, 'output_tokens' => 300, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0, 'cost_nanos' => 5_000_000, 'duration_ms' => 3_000]);
    calls()->create(['outcome' => ModelCallOutcome::Failed, 'input_tokens' => null, 'output_tokens' => null, 'cost_nanos' => null, 'duration_ms' => 2_000]);
    calls()->create(['created_at' => now()->subDays(10)]);

    $report = usageReport()->byModel(CarbonImmutable::now()->subDay(), CarbonImmutable::now());

    expect($report['models'])->toBe([[
        'provider' => 'anthropic',
        'model' => 'claude-test-1.5',
        'currency' => 'USD',
        'calls' => 3,
        'accepted' => 1,
        'rejected' => 1,
        'failed' => 1,
        'input_tokens' => 2_000,
        'output_tokens' => 500,
        'cost_nanos' => 8_000_000,
        'unsettled_cost_nanos' => 5_000_000,
        'cache_read_tokens' => 500,
        'cache_write_tokens' => 100,
        'hit_rate_bps' => 2_500,
        'saved_nanos' => 500 * (2_000 - 200) - 100 * (2_500 - 2_000),
        'wasted_tokens' => 1_300,
        'average_ms' => 2_000,
        'p95_ms' => 3_000,
    ]])->and($report['unpriced'])->toBe([]);
});

it('leaves the 95th percentile at zero without latency', function () {
    calls()->create();

    expect(usageReport()->byModel(CarbonImmutable::now(), CarbonImmutable::now(), latency: false)['models'][0]['p95_ms'])->toBe(0);
});

it('reports a loss when cache writes cost more than reads saved', function () {
    calls()->create(['cache_read_tokens' => 0, 'cache_write_tokens' => 1_000, 'cache_write_nanos' => 2_500, 'input_nanos' => 2_000]);

    $report = usageReport()->byDay(CarbonImmutable::now()->subDay(), CarbonImmutable::now());

    expect($report['days'])->toHaveCount(1)
        ->and($report['days'][0]['saved_nanos'])->toBe(-500_000);
});

it('reports cost per day and lists unpriced models', function () {
    $yesterday = now()->subDay()->setTime(12, 0);
    calls()->count(2)->create();
    calls()->create(['created_at' => $yesterday]);
    calls()->create(['outcome' => ModelCallOutcome::Failed, 'cost_nanos' => 1_000]);
    calls()->create(['provider' => 'openai', 'model' => 'gpt-unknown', 'currency' => null, 'input_nanos' => null, 'output_nanos' => null, 'cache_read_nanos' => null, 'cache_write_nanos' => null, 'cost_nanos' => null]);

    $report = usageReport()->byDay(CarbonImmutable::now()->subDay(), CarbonImmutable::now());

    expect(array_map(fn (array $day): array => [$day['date'], $day['provider'], $day['model'], $day['calls'], $day['cost_nanos'], $day['unsettled_cost_nanos']], $report['days']))->toBe([
        [now()->toDateString(), 'anthropic', 'claude-test-1.5', 3, 8_001_000, 1_000],
        [now()->toDateString(), 'openai', 'gpt-unknown', 1, null, 0],
        [$yesterday->toDateString(), 'anthropic', 'claude-test-1.5', 1, 4_000_000, 0],
    ])->and($report['unpriced'])->toBe(['openai gpt-unknown']);
});

it('reports the prompt cache hit rate per day', function () {
    calls()->create(['input_tokens' => 1_000, 'cache_read_tokens' => 250]);
    calls()->create(['input_tokens' => 0, 'output_tokens' => 0, 'created_at' => now()->subDay()]);

    expect(usageReport()->dailyHitRate(CarbonImmutable::now()->subDay(), CarbonImmutable::now()))->toBe([
        ['date' => now()->subDay()->toDateString(), 'hit_rate_bps' => null],
        ['date' => now()->toDateString(), 'hit_rate_bps' => 2_500],
    ]);
});

it('reports large cache hit rates without overflow', function (int $input, int $cacheRead, int $expected) {
    calls()->create([
        'input_tokens' => $input,
        'cache_read_tokens' => $cacheRead,
        'input_nanos' => 0,
        'cache_read_nanos' => 0,
    ]);

    $now = CarbonImmutable::now();

    expect(usageReport()->byModel($now, $now)['models'][0]['hit_rate_bps'])->toBe($expected)
        ->and(usageReport()->dailyHitRate($now, $now)[0]['hit_rate_bps'])->toBe($expected);
})->with([
    [1_000_000_000_000_000, 1_000_000_000_000_000, 10_000],
    [1_000_000_000_000_000, 999_999_999_999_999, 9_999],
    [1_000_000_000_000_000, 1_500_000_000_000_000, 15_000],
    [PHP_INT_MAX, PHP_INT_MAX - 1, 9_999],
    [1_000_000_000_000_000, -999_999_999_999_999, -9_999],
    [-1_000_000_000_000_000, 999_999_999_999_999, -9_999],
    [PHP_INT_MIN, PHP_INT_MAX, -9_999],
]);
