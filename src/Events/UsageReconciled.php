<?php

namespace Ikidnapmyself\AiCostTracker\Events;

use Ikidnapmyself\AiCostTracker\Reconciliation\Reconciliation;

/**
 * A day was reconciled. Dispatched for every status, so a listener can tell a skipped day from a matching one.
 */
final readonly class UsageReconciled
{
    public function __construct(public Reconciliation $reconciliation) {}
}
