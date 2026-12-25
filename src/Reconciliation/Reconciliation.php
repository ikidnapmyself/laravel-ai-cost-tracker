<?php

namespace Ikidnapmyself\AiCostTracker\Reconciliation;

use Carbon\CarbonImmutable;

/**
 * One UTC day's recorded tokens against each provider's report.
 */
final readonly class Reconciliation
{
    /**
     * @param  list<string>  $findings  every model whose tokens differ beyond the tolerance, and every report that couldn't be read
     * @param  list<string>  $skipped  every provider that wasn't checked, and why
     */
    public function __construct(
        public ReconciliationStatus $status,
        public CarbonImmutable $day,
        public array $findings = [],
        public array $skipped = [],
    ) {}

    public function passed(): bool
    {
        return $this->status === ReconciliationStatus::Passed;
    }
}
