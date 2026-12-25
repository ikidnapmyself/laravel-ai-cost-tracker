<?php

namespace Ikidnapmyself\AiCostTracker\Console;

use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\Tracker;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class RetrySettlementsCommand extends Command
{
    protected $signature = 'ai-cost-tracker:retry-settlements';

    protected $description = 'Run the gate again for every call whose settle or void failed';

    public function handle(Tracker $tracker): int
    {
        $retried = 0;
        $failed = 0;

        ModelCall::query()->settlementFailed()->chunkById(100, function ($calls) use ($tracker, &$retried, &$failed): void {
            foreach ($calls as $call) {
                try {
                    $tracker->retry($call) ? $retried++ : $failed++;
                } catch (InvalidArgumentException $e) {
                    $failed++;
                    $this->components->error("{$call->id}: {$e->getMessage()}");
                }
            }
        });

        if ($retried + $failed === 0) {
            $this->components->info('No failed settlements.');

            return self::SUCCESS;
        }

        $failed === 0
            ? $this->components->info("{$retried} settled.")
            : $this->components->error("{$retried} settled, {$failed} still failing.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
