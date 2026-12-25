<?php

namespace Ikidnapmyself\AiCostTracker\Contracts;

use Ikidnapmyself\AiCostTracker\TokenUsage;

/**
 * Reads the token counts out of a provider's or an SDK's response.
 */
interface UsageSource
{
    /**
     * Null when the response carries no usage this source understands.
     */
    public function usage(mixed $response): ?TokenUsage;
}
