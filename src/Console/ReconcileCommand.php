<?php

namespace Ikidnapmyself\AiCostTracker\Console;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiCostTracker\Reconciliation\Reconciler;
use Ikidnapmyself\AiCostTracker\Reconciliation\ReconciliationStatus;
use Illuminate\Console\Command;

final class ReconcileCommand extends Command
{
    protected $signature = 'ai-cost-tracker:reconcile {date? : The UTC day to check, yesterday by default}';

    protected $description = "Compare recorded tokens with each provider's own usage report";

    public function handle(Reconciler $reconciler): int
    {
        $date = $this->argument('date');
        $day = is_string($date) ? CarbonImmutable::parse($date, 'UTC') : CarbonImmutable::now('UTC')->subDay();
        $result = $reconciler->day($day);

        foreach ($result->skipped as $line) {
            $this->components->warn($line);
        }

        foreach ($result->findings as $line) {
            $this->components->error($line);
        }

        match ($result->status) {
            ReconciliationStatus::Passed => $this->components->info("Recorded usage matches the provider reports for {$result->day->toDateString()}."),
            ReconciliationStatus::Skipped => $this->components->warn("Reconciliation skipped for {$result->day->toDateString()}: no provider has an admin key."),
            ReconciliationStatus::Failed => $this->components->error("Recorded usage doesn't match the provider reports for {$result->day->toDateString()}."),
        };

        return $result->status === ReconciliationStatus::Failed ? self::FAILURE : self::SUCCESS;
    }
}
