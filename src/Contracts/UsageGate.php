<?php

namespace Ikidnapmyself\AiCostTracker\Contracts;

use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\UsageRequest;

/**
 * Decides whether a call may be made, and what happens once it's done. The tracker records every call itself, so a
 * gate only allows, settles and voids.
 *
 * Only authorize() may throw, and its exception reaches the caller before the call is made. By the time settle() or
 * void() runs the provider has answered, so the tracker never lets their exceptions reach the caller: it reports
 * them, marks the record and dispatches SettlementFailed, and the call can be retried with Tracker::retry().
 * Key any charge on $authorization->id, which is also $call->id, so a retry charges once.
 */
interface UsageGate
{
    /**
     * Called before the call.
     *
     * @throws UsageRefused when the call may not be made
     */
    public function authorize(UsageRequest $request): Authorization;

    /**
     * Called after a successful call, with its record. The record is unsaved when recording it failed.
     */
    public function settle(Authorization $authorization, ModelCall $call): void;

    /**
     * Called after a rejected or failed call, with its record. The record is unsaved when recording it failed.
     */
    public function void(Authorization $authorization, ModelCall $call): void;
}
