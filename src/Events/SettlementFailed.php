<?php

namespace Ikidnapmyself\AiCostTracker\Events;

use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Throwable;

/**
 * The gate threw while settling or voiding a call the provider had already answered. The call is marked with
 * settlement_failed_at when it was recorded, and Tracker::retry() runs the gate again.
 */
final readonly class SettlementFailed
{
    public function __construct(
        public Authorization $authorization,
        public ModelCall $call,
        public Throwable $exception,
    ) {}
}
