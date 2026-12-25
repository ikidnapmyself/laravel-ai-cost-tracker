<?php

namespace Ikidnapmyself\AiCostTracker\Reconciliation;

enum ReconciliationStatus: string
{
    case Passed = 'passed';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
