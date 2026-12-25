<?php

namespace Ikidnapmyself\AiCostTracker\Gates;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;

/**
 * Enforces daily caps on settled calls and charges nobody. Rejected and failed calls don't count. The count is read
 * at authorization, so calls authorized at the same moment can each pass the last free slot.
 */
class CapOnlyGate implements UsageGate
{
    public function __construct(private Repository $config) {}

    public function authorize(UsageRequest $request): Authorization
    {
        $total = $this->limit('daily_total');

        if ($total !== null && ($used = $this->used()) >= $total) {
            throw new UsageRefused("The daily cap of {$total} calls is reached.", $total, $used);
        }

        $perActor = $this->limit('daily_per_actor');

        if ($perActor !== null && $request->actor !== null && ($used = $this->used($request->actor)) >= $perActor) {
            throw new UsageRefused("The daily cap of {$perActor} calls per actor is reached.", $perActor, $used);
        }

        return new Authorization($request);
    }

    public function settle(Authorization $authorization, ModelCall $call): void {}

    public function void(Authorization $authorization, ModelCall $call): void {}

    /**
     * @param  'daily_per_actor'|'daily_total'  $cap
     */
    public function limit(string $cap): ?int
    {
        $limit = $this->config->get("ai-cost-tracker.caps.{$cap}");

        return is_numeric($limit) ? (int) $limit : null;
    }

    /**
     * Settled calls on a day in the app's timezone, today by default, for one actor or for everyone.
     */
    public function used(?Model $actor = null, ?CarbonInterface $day = null): int
    {
        $from = CarbonImmutable::instance($day ?? now())->startOfDay();

        $query = ModelCall::query()
            ->where('outcome', ModelCallOutcome::Accepted)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $from->addDay());

        return ($actor === null ? $query : $query->forActor($actor))->count();
    }

    /**
     * Calls the actor has left today, never below zero. Null when there's no per-actor cap.
     */
    public function left(Model $actor): ?int
    {
        $limit = $this->limit('daily_per_actor');

        return $limit === null ? null : max(0, $limit - $this->used($actor));
    }
}
