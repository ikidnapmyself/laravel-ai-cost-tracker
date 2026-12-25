<?php

namespace Ikidnapmyself\AiCostTracker;

use Illuminate\Database\Eloquent\Model;

/**
 * A call about to be made: which model, what it's for and who asked.
 */
final readonly class UsageRequest
{
    /**
     * @param  Model  $subject  what the call is for, stored as a polymorphic relation
     * @param  Model|null  $actor  who asked for it, if anyone
     * @param  TokenUsage|null  $estimate  the tokens the caller expects, for gates that reserve ahead
     */
    public function __construct(
        public string $provider,
        public string $model,
        public Model $subject,
        public ?Model $actor = null,
        public ?TokenUsage $estimate = null,
    ) {}
}
