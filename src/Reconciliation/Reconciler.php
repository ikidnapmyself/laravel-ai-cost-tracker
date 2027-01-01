<?php

namespace Ikidnapmyself\AiCostTracker\Reconciliation;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiCostTracker\Contracts\ProviderBilling;
use Ikidnapmyself\AiCostTracker\Events\UsageReconciled;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use InvalidArgumentException;
use Throwable;

/**
 * The tokens we recorded against what each provider says it billed. Every outcome counts, since the provider bills
 * a rejected reply too. The provider's invoice stays the truth: this only shows where the record and the report
 * drift apart.
 *
 * @phpstan-import-type ModelUsage from ProviderBilling
 */
final class Reconciler
{
    public function __construct(private Container $container, private Repository $config, private Dispatcher $events) {}

    public function day(CarbonImmutable $day): Reconciliation
    {
        $day = CarbonImmutable::parse($day->toDateString(), 'UTC');
        $findings = [];
        $skipped = [];
        $checked = 0;

        foreach ($this->drivers() as $billing) {
            if (! $billing->configured()) {
                $skipped[] = "{$billing->provider()}: no admin key, so its usage report wasn't read.";

                continue;
            }

            $checked++;

            try {
                $theirs = $billing->day($day);
            } catch (Throwable $e) {
                report($e);
                $findings[] = "{$billing->provider()}: the usage report couldn't be read: {$e->getMessage()}";

                continue;
            }

            $ours = $this->recorded($billing->provider(), $day);

            foreach (array_unique([...array_keys($ours), ...array_keys($theirs)]) as $model) {
                foreach (['input', 'output'] as $side) {
                    $recorded = $ours[$model][$side] ?? 0;
                    $billed = $theirs[$model][$side] ?? 0;

                    if (abs($recorded - $billed) > $this->tolerance($recorded, $billed)) {
                        $findings[] = "{$billing->provider()} {$model}: recorded {$recorded} {$side} tokens, the provider reported {$billed}.";
                    }
                }
            }
        }

        $status = match (true) {
            $checked === 0 => ReconciliationStatus::Skipped,
            $findings === [] => ReconciliationStatus::Passed,
            default => ReconciliationStatus::Failed,
        };

        $reconciliation = new Reconciliation($status, $day, $findings, $skipped);

        try {
            $this->events->dispatch(new UsageReconciled($reconciliation));
        } catch (Throwable $e) {
            report($e);
        }

        return $reconciliation;
    }

    /**
     * @return list<ProviderBilling>
     */
    private function drivers(): array
    {
        $classes = $this->config->get('ai-cost-tracker.billing.drivers');

        return array_values(array_map(function (mixed $class): ProviderBilling {
            $driver = is_string($class) ? $this->container->make($class) : null;

            return $driver instanceof ProviderBilling ? $driver : throw new InvalidArgumentException('Every ai-cost-tracker.billing.drivers entry must implement '.ProviderBilling::class.'.');
        }, is_array($classes) ? $classes : []));
    }

    /**
     * Rows are stored in the app's timezone, so the UTC day is converted before comparing.
     *
     * @return array<string, ModelUsage>
     */
    private function recorded(string $provider, CarbonImmutable $day): array
    {
        $timezone = (string) $this->config->get('app.timezone', 'UTC');

        return ModelCall::query()
            ->where('provider', $provider)
            ->where('created_at', '>=', $day->setTimezone($timezone))
            ->where('created_at', '<', $day->addDay()->setTimezone($timezone))
            ->groupBy('model')
            ->toBase()
            ->selectRaw('model, COALESCE(SUM(input_tokens), 0) as input, COALESCE(SUM(output_tokens), 0) as output')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->model => ['input' => (int) $row->input, 'output' => (int) $row->output]])
            ->all();
    }

    private function tolerance(int $recorded, int $billed): float
    {
        return max((float) $this->config->get('ai-cost-tracker.reconcile.tolerance', 0) * max($recorded, $billed), (int) $this->config->get('ai-cost-tracker.reconcile.min_tokens', 0));
    }
}
