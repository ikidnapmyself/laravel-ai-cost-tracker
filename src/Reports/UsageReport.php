<?php

namespace Ikidnapmyself\AiCostTracker\Reports;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * What model calls cost at list price and how they behaved: outcomes, prompt-cache savings and latency. Money is in
 * nanos of the provider's currency and never converted. Days are in the app's timezone, both ends included.
 *
 * @phpstan-type ModelRow array{provider: string, model: string, currency: string|null, calls: int, accepted: int, rejected: int, failed: int, input_tokens: int, output_tokens: int, cache_read_tokens: int, cache_write_tokens: int, cost_nanos: int|null, unsettled_cost_nanos: int, hit_rate_bps: int|null, saved_nanos: int, wasted_tokens: int, average_ms: int, p95_ms: int}
 * @phpstan-type DayRow array{date: string, provider: string, model: string, currency: string|null, calls: int, accepted: int, rejected: int, failed: int, input_tokens: int, output_tokens: int, cost_nanos: int|null, unsettled_cost_nanos: int, saved_nanos: int}
 * @phpstan-type HitRateRow array{date: string, hit_rate_bps: int|null}
 * @phpstan-type ModelReport array{from: string, to: string, models: list<ModelRow>, unpriced: list<string>}
 * @phpstan-type DayReport array{from: string, to: string, days: list<DayRow>, unpriced: list<string>}
 */
final class UsageReport
{
    /**
     * One row per provider, model and currency. Without latency the 95th percentile is left at zero and the
     * durations aren't read.
     *
     * @return ModelReport
     */
    public function byModel(CarbonImmutable $from, CarbonImmutable $to, bool $latency = true): array
    {
        $rows = $this->totals($from, $to)
            ->selectRaw('COALESCE(SUM(cache_read_tokens), 0) as cache_read_tokens, COALESCE(SUM(cache_write_tokens), 0) as cache_write_tokens')
            ->selectRaw('COALESCE(SUM(CASE WHEN outcome = ? THEN 0 ELSE COALESCE(input_tokens, 0) + COALESCE(output_tokens, 0) END), 0) as wasted_tokens', [ModelCallOutcome::Accepted->value])
            ->selectRaw('AVG(duration_ms) as average_ms')
            ->groupBy('provider', 'model', 'currency')
            ->orderBy('provider')
            ->orderBy('model')
            ->get();

        $durations = $latency ? $this->durations($from, $to) : [];

        $models = array_values($rows->map(fn (object $row): array => [
            ...$this->common($row),
            'cache_read_tokens' => (int) $row->cache_read_tokens,
            'cache_write_tokens' => (int) $row->cache_write_tokens,
            'hit_rate_bps' => self::hitRate((int) $row->cache_read_tokens, (int) $row->input_tokens),
            'saved_nanos' => (int) $row->saved_nanos,
            'wasted_tokens' => (int) $row->wasted_tokens,
            'average_ms' => (int) round((float) $row->average_ms),
            'p95_ms' => self::percentile($durations["{$row->provider}|{$row->model}"] ?? [], 95),
        ])->all());

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'models' => $models, 'unpriced' => self::unpriced($models)];
    }

    /**
     * One row per day, provider, model and currency, newest day first.
     *
     * @return DayReport
     */
    public function byDay(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->totals($from, $to)
            ->selectRaw('DATE(created_at) as day')
            ->groupByRaw('DATE(created_at), provider, model, currency')
            ->orderByDesc('day')
            ->orderBy('provider')
            ->orderBy('model')
            ->get();

        $days = array_values($rows->map(fn (object $row): array => [
            'date' => (string) $row->day,
            ...$this->common($row),
            'saved_nanos' => (int) $row->saved_nanos,
        ])->all());

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days, 'unpriced' => self::unpriced($days)];
    }

    /**
     * Cache reads over every input token per day, oldest first.
     *
     * @return list<HitRateRow>
     */
    public function dailyHitRate(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values($this->range($from, $to)
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw('COALESCE(SUM(input_tokens), 0) as input_tokens, COALESCE(SUM(cache_read_tokens), 0) as cache_read_tokens')
            ->groupByRaw('DATE(created_at)')
            ->orderBy('day')
            ->get()
            ->map(fn (object $row): array => [
                'date' => (string) $row->day,
                'hit_rate_bps' => self::hitRate((int) $row->cache_read_tokens, (int) $row->input_tokens),
            ])
            ->all());
    }

    private function range(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return ModelCall::query()
            ->where('created_at', '>=', $from->startOfDay())
            ->where('created_at', '<', $to->addDay()->startOfDay())
            ->toBase();
    }

    /**
     * Saved is what cache reads saved against the input price, less what cache writes cost above it.
     */
    private function totals(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $this->range($from, $to)
            ->selectRaw('provider, model, currency')
            ->selectRaw('COUNT(*) as calls')
            ->selectRaw('SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as accepted', [ModelCallOutcome::Accepted->value])
            ->selectRaw('SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as rejected', [ModelCallOutcome::Rejected->value])
            ->selectRaw('SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as failed', [ModelCallOutcome::Failed->value])
            ->selectRaw('COALESCE(SUM(input_tokens), 0) as input_tokens, COALESCE(SUM(output_tokens), 0) as output_tokens')
            ->selectRaw('SUM(cost_nanos) as cost_nanos')
            ->selectRaw('COALESCE(SUM(CASE WHEN outcome = ? THEN 0 ELSE cost_nanos END), 0) as unsettled_cost_nanos', [ModelCallOutcome::Accepted->value])
            ->selectRaw('COALESCE(SUM(COALESCE(cache_read_tokens, 0) * (input_nanos - cache_read_nanos) - COALESCE(cache_write_tokens, 0) * (cache_write_nanos - input_nanos)), 0) as saved_nanos');
    }

    /**
     * @return array{provider: string, model: string, currency: string|null, calls: int, accepted: int, rejected: int, failed: int, input_tokens: int, output_tokens: int, cost_nanos: int|null, unsettled_cost_nanos: int}
     */
    private function common(stdClass $row): array
    {
        return [
            'provider' => (string) $row->provider,
            'model' => (string) $row->model,
            'currency' => $row->currency === null ? null : (string) $row->currency,
            'calls' => (int) $row->calls,
            'accepted' => (int) $row->accepted,
            'rejected' => (int) $row->rejected,
            'failed' => (int) $row->failed,
            'input_tokens' => (int) $row->input_tokens,
            'output_tokens' => (int) $row->output_tokens,
            'cost_nanos' => $row->cost_nanos === null ? null : (int) $row->cost_nanos,
            'unsettled_cost_nanos' => (int) $row->unsettled_cost_nanos,
        ];
    }

    /**
     * @return array<string, list<int>>
     */
    private function durations(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $durations = [];

        foreach ($this->range($from, $to)->orderBy('duration_ms')->get(['provider', 'model', 'duration_ms']) as $row) {
            $durations["{$row->provider}|{$row->model}"][] = (int) $row->duration_ms;
        }

        return $durations;
    }

    /**
     * @param  list<array{provider: string, model: string, currency: string|null}>  $rows
     * @return list<string>
     */
    private static function unpriced(array $rows): array
    {
        return array_values(array_unique(array_map(
            fn (array $row): string => "{$row['provider']} {$row['model']}",
            array_filter($rows, fn (array $row): bool => $row['currency'] === null),
        )));
    }

    private static function hitRate(int $cacheRead, int $input): ?int
    {
        if ($input === 0) {
            return null;
        }

        $negative = ($cacheRead < 0) !== ($input < 0);
        $cacheRead = $cacheRead > 0 ? -$cacheRead : $cacheRead;
        $input = $input > 0 ? -$input : $input;
        $whole = intdiv($cacheRead, $input);
        $remainder = $cacheRead % $input;
        $low = 0;
        $high = 10_000;

        // Compare negative magnitudes against the rounded-up threshold without overflowing.
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            $threshold = intdiv($input, 10_000) * $mid + intdiv(($input % 10_000) * $mid - 9_999, 10_000);

            if ($remainder <= $threshold) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        $rate = $whole * 10_000 + $low;

        return $negative ? -$rate : $rate;
    }

    /**
     * Nearest rank on a sorted list.
     *
     * @param  list<int>  $sorted
     */
    private static function percentile(array $sorted, int $percent): int
    {
        if ($sorted === []) {
            return 0;
        }

        return $sorted[max(0, (int) ceil(count($sorted) * $percent / 100) - 1)];
    }
}
